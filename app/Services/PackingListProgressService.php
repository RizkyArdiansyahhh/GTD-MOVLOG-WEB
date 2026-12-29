<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Exceptions\BusinessException;
use App\Models\Document;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PackingListProgressService
{
    public function __construct(
        private readonly MovementService $movementService,
    ) {}

    /**
     * Sync packing_list_items from a Packing List (or fallback CI) document.
     * Upserts by (shipping_session_id, line_no). Items removed from an updated
     * document are marked is_active = false (never deleted if referenced by logs).
     *
     * @return array{synced: int, deactivated: int, unparseable: array<int, array<string, mixed>>}
     */
    public function syncFromDocument(ShippingSession $session, ?Document $document): array
    {
        if (!$document) {
            return ['synced' => 0, 'deactivated' => 0, 'unparseable' => []];
        }

        $data = is_array($document->document_data) ? $document->document_data : [];
        $rawItems = null;
        if (!empty($data['cargoDetail']) && is_array($data['cargoDetail'])) {
            $rawItems = $data['cargoDetail'];
        } elseif (!empty($data['items']) && is_array($data['items'])) {
            $rawItems = $data['items'];
        }

        if ($rawItems === null) {
            return [
                'synced'      => 0,
                'deactivated' => 0,
                'unparseable' => [[
                    'document_id' => (string) $document->id,
                    'reason'      => 'document_data lacks cargoDetail[] or items[]',
                ]],
            ];
        }

        $synced = 0;
        $deactivated = 0;
        $unparseable = [];
        $seenLineNos = [];

        DB::transaction(function () use ($session, $document, $rawItems, &$synced, &$deactivated, &$unparseable, &$seenLineNos) {
            $existingByLineNo = PackingListItem::where('shipping_session_id', $session->id)
                ->get()
                ->keyBy('line_no');

            $now = now();
            $toInsert = [];
            $lineNo = 0;

            foreach ($rawItems as $idx => $raw) {
                if (!is_array($raw)) {
                    $unparseable[] = ['line_index' => $idx, 'reason' => 'non-array item'];
                    continue;
                }

                $name = trim((string) ($raw['descriptionOfGoods'] ?? $raw['name'] ?? $raw['description'] ?? ''));
                $marksRaw = trim((string) ($raw['marksNumber'] ?? $raw['marks_number'] ?? $raw['marking_number'] ?? ''));
                $marksNumber = ($marksRaw !== '' && $marksRaw !== '-' && strtoupper($marksRaw) !== 'N/M')
                    ? Str::limit($marksRaw, 150, '')
                    : null;

                [$qty, $unit] = $this->resolveCargoQuantityAndUnit($raw, $session->unit);

                if ($name === '' || $qty <= 0) {
                    $unparseable[] = ['line_index' => $idx, 'reason' => 'missing item_name or non-positive total_quantity'];
                    continue;
                }

                $lineNo++;
                $seenLineNos[] = $lineNo;
                $safeName = Str::limit($name, 255, '...');
                $safeUnit = Str::limit($unit, 50, '');

                /** @var PackingListItem|null $existingItem */
                $existingItem = $existingByLineNo->get($lineNo);

                if ($existingItem && $existingItem->measure_type_override) {
                    $measureType = $existingItem->measure_type;
                    $keepOverride = true;
                } else {
                    $measureType = $this->inferMeasureType($safeUnit, $raw['measure_type'] ?? null);
                    $keepOverride = false;
                }

                if ($existingItem) {
                    $existingItem->update([
                        'source_document_id'    => $document->id,
                        'item_name'             => $safeName,
                        'marks_number'          => $marksNumber,
                        'total_quantity'        => $qty,
                        'unit'                  => $safeUnit,
                        'measure_type'          => $measureType,
                        'measure_type_override' => $keepOverride,
                        'is_active'             => true,
                    ]);
                } else {
                    $toInsert[] = [
                        'id'                    => strtolower((string) Str::ulid()),
                        'shipping_session_id'   => $session->id,
                        'source_document_id'    => $document->id,
                        'line_no'               => $lineNo,
                        'item_name'             => $safeName,
                        'marks_number'          => $marksNumber,
                        'total_quantity'        => $qty,
                        'unit'                  => $safeUnit,
                        'measure_type'          => $measureType,
                        'measure_type_override' => $keepOverride,
                        'is_active'             => true,
                        'created_at'            => $now,
                        'updated_at'            => $now,
                    ];
                }
                $synced++;
            }

            if (!empty($toInsert)) {
                foreach (array_chunk($toInsert, 200) as $chunk) {
                    PackingListItem::insert($chunk);
                }
            }

            if (!empty($seenLineNos)) {
                $deactivated = PackingListItem::where('shipping_session_id', $session->id)
                    ->whereNotIn('line_no', $seenLineNos)
                    ->where('is_active', true)
                    ->update([
                        'is_active'  => false,
                        'updated_at' => $now,
                    ]);
            }

            $this->refreshSessionCargoType($session);
        });

        return [
            'synced'      => $synced,
            'deactivated' => $deactivated,
            'unparseable' => $unparseable,
        ];
    }

    /**
     * Resolve authoritative tracking quantity & unit from a SubmitBerkas cargoDetail/item row.
     *
     * Rules:
     * 1. Empty string "" is treated as missing (fixes PHP ?? fallback bug).
     * 2. If packageUnitMeasurement is an explicit COUNT unit (e.g. Unit, Pcs, Box, Pallet)
     *    and quantityOfPackage > 0, prefer COUNT package tracking so discrete items are NOT
     *    silently converted into BULK (KGS) just because Gross Weight is present in goodsQuantities[].
     * 3. Otherwise (BULK/empty package unit or legacy rows), prefer quantityOfGoods -> quantity -> quantityOfPackage.
     *
     * @param  array<string, mixed>  $raw
     * @return array{0: float, 1: string}
     */
    public function resolveCargoQuantityAndUnit(array $raw, ?string $fallbackSessionUnit = null): array
    {
        $pkgQty = $this->parsePositiveNumeric($raw['quantityOfPackage'] ?? null);
        $pkgUnit = $this->firstNonEmptyString([$raw['packageUnitMeasurement'] ?? null]);

        if ($pkgQty !== null && ($pkgUnit === null || !$this->isBulkUnitString($pkgUnit))) {
            $safeSessionUnit = $this->firstNonEmptyString([$fallbackSessionUnit]);
            $resolvedPkgUnit = $pkgUnit
                ?? ($safeSessionUnit !== null && !$this->isBulkUnitString($safeSessionUnit) ? $safeSessionUnit : null)
                ?? 'PKG';

            return [$pkgQty, $resolvedPkgUnit];
        }

        $goodsQty = $this->parsePositiveNumeric($raw['quantityOfGoods'] ?? null);
        $goodsUnit = $this->firstNonEmptyString([$raw['goodsUnitMeasurement'] ?? null]);
        if ($goodsQty !== null) {
            $resolvedUnit = $goodsUnit
                ?? $this->firstNonEmptyString([$raw['unit'] ?? null, $pkgUnit, $fallbackSessionUnit])
                ?? 'UNIT';
            return [$goodsQty, $resolvedUnit];
        }

        $genericQty = $this->parsePositiveNumeric($raw['quantity'] ?? null);
        if ($genericQty !== null) {
            $resolvedUnit = $this->firstNonEmptyString([$raw['unit'] ?? null, $goodsUnit, $pkgUnit, $fallbackSessionUnit])
                ?? 'UNIT';
            return [$genericQty, $resolvedUnit];
        }

        if ($pkgQty !== null) {
            $resolvedUnit = $this->firstNonEmptyString([$pkgUnit, $goodsUnit, $raw['unit'] ?? null, $fallbackSessionUnit])
                ?? 'UNIT';
            return [$pkgQty, $resolvedUnit];
        }

        $fallbackUnit = $this->firstNonEmptyString([$goodsUnit, $raw['unit'] ?? null, $pkgUnit, $fallbackSessionUnit]) ?? 'UNIT';
        return [0.0, $fallbackUnit];
    }

    private function parsePositiveNumeric(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '' || !is_numeric($str)) {
            return null;
        }
        $num = (float) $str;
        return $num > 0 ? $num : null;
    }

    /**
     * @param  array<int, mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            $str = trim((string) $candidate);
            if ($str !== '' && $str !== '-') {
                return $str;
            }
        }
        return null;
    }

    private function isBulkUnitString(string $unit): bool
    {
        $upper = strtoupper(trim($unit));
        if ($upper === '' || $upper === 'BULK') {
            return true;
        }
        $bulkUnits = array_map('strtoupper', (array) config('packing_list.bulk_units', [
            'TON', 'TONS', 'MT', 'METRIC TON', 'METRIC TONS', 'KG', 'KGS', 'M3', 'CBM', 'LITER', 'L',
        ]));
        return in_array($upper, $bulkUnits, true);
    }

    /**
     * Derive shipping_sessions.cargo_type from active packing_list_items.
     */
    public function refreshSessionCargoType(ShippingSession $session): string
    {
        $types = PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->distinct()
            ->pluck('measure_type')
            ->all();

        $cargoType = PackingListItem::MEASURE_COUNT;
        if (count($types) === 1) {
            $cargoType = (string) $types[0];
        } elseif (in_array(PackingListItem::MEASURE_BULK, $types, true) && in_array(PackingListItem::MEASURE_COUNT, $types, true)) {
            $cargoType = 'MIXED';
        } elseif (in_array(PackingListItem::MEASURE_BULK, $types, true)) {
            $cargoType = PackingListItem::MEASURE_BULK;
        } elseif (empty($types)) {
            $cargoType = $this->inferMeasureType((string) ($session->unit ?? 'UNIT'), null);
        }

        if ($session->cargo_type !== $cargoType) {
            $session->update(['cargo_type' => $cargoType]);
        }

        return $cargoType;
    }

    /**
     * Record an immutable quantity_log entry inside an active transaction.
     * Supersedes any prior non-void log for the same (report, action, item) by
     * voiding the old row and inserting a new row (never UPDATE quantity).
     *
     * @return array{log: QuantityLog|null, warnings: array<int, array<string, mixed>>}
     *
     * @throws BusinessException
     */
    public function recordQuantityFromReport(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        ?Movement $movement,
        Report $report,
        array $fieldValues,
        string $reportedBy,
        ?string $actionKey = null,
        ?string $clientEventId = null,
    ): array {
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 0);
        $stageMap = config('packing_list.stage_quantity_fields', []);

        // Detect which quantity field was submitted
        $detectedFieldKey = null;
        $detectedActionKey = $actionKey;
        $rawQty = null;

        $candidateFields = [
            1 => ['action' => 'bongkar_mv',      'field' => 'jumlah_dipindah_sesi'],
            2 => ['action' => 'discharge_port',  'field' => 'jumlah_didischarge_sesi'],
            3 => ['action' => 'muat_barang',     'field' => 'quantity_moved'],
            4 => ['action' => 'penerimaan_site', 'field' => 'jumlah_diterima'],
        ];

        // Override with config if customized
        foreach ($stageMap as $seq => $cfg) {
            if (is_array($cfg) && !empty($cfg['field_key'])) {
                $candidateFields[(int) $seq] = [
                    'action' => (string) ($cfg['action_key'] ?? ($candidateFields[(int) $seq]['action'] ?? 'operational')),
                    'field'  => (string) $cfg['field_key'],
                ];
            }
        }

        // First prefer the current stage's mapped field, then check all known quantity fields
        if (isset($candidateFields[$sequence])) {
            $fk = $candidateFields[$sequence]['field'];
            if (array_key_exists($fk, $fieldValues) && $fieldValues[$fk] !== null && $fieldValues[$fk] !== '') {
                $detectedFieldKey = $fk;
                $detectedActionKey = $detectedActionKey ?: $candidateFields[$sequence]['action'];
                $rawQty = $fieldValues[$fk];
            }
        }

        if ($detectedFieldKey === null) {
            foreach ($candidateFields as $cfg) {
                $fk = $cfg['field'];
                if (array_key_exists($fk, $fieldValues) && $fieldValues[$fk] !== null && $fieldValues[$fk] !== '') {
                    $detectedFieldKey = $fk;
                    $detectedActionKey = $detectedActionKey ?: $cfg['action'];
                    $rawQty = $fieldValues[$fk];
                    break;
                }
            }
        }

        if ($detectedFieldKey === null) {
            return ['log' => null, 'warnings' => []];
        }

        // Single source of truth (discharge_sessions): disable quantity_logs creation
        // from legacy report fields in bongkar_mv / discharge_port to prevent double counting.
        if (in_array($detectedFieldKey, ['jumlah_dipindah_sesi', 'jumlah_didischarge_sesi'], true)) {
            return ['log' => null, 'warnings' => []];
        }

        $activeItems = PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        // If session has no packing_list_items at all, skip quantity_logs (legacy test compatibility)
        if ($activeItems->isEmpty()) {
            return ['log' => null, 'warnings' => []];
        }

        // Multi-item support (Step 3 muat_barang & Step 4 penerimaan_site)
        if (isset($fieldValues['packing_list_items'])) {
            $rawMulti = $fieldValues['packing_list_items'];
            if (is_string($rawMulti)) {
                $decoded = json_decode($rawMulti, true);
                $rawMulti = is_array($decoded) ? $decoded : [];
            }
            if (is_array($rawMulti) && !empty($rawMulti)) {
                $effectiveAction = $detectedActionKey ?: ($candidateFields[$sequence]['action'] ?? 'operational');
                $baseEventId = $clientEventId && trim($clientEventId) !== ''
                    ? trim($clientEventId)
                    : sprintf('rpt:%s:%s:%s', $report->id, $effectiveAction, Str::ulid());

                $processedItemIds = [];
                $allWarnings = [];
                $lastLog = null;
                $now = now();

                foreach ($rawMulti as $entry) {
                    if (!is_array($entry)) {
                        continue;
                    }
                    $entryQtyRaw = $entry['quantity'] ?? null;
                    if (!is_numeric($entryQtyRaw)) {
                        throw new BusinessException('Nilai kuantitas harus berupa angka yang valid.', 422);
                    }
                    $entryQty = (float) $entryQtyRaw;
                    if ($entryQty <= 0) {
                        throw new BusinessException('Kuantitas yang dilaporkan harus lebih besar dari 0.', 422);
                    }

                    $entryItem = $this->resolvePackingListItem($activeItems, [
                        'packing_list_item_id' => $entry['packing_list_item_id'] ?? null,
                        'packing_list_item'    => $entry['item_name'] ?? $entry['packing_list_item'] ?? null,
                    ]);

                    if ($entryItem->measure_type === PackingListItem::MEASURE_COUNT && abs($entryQty - round($entryQty)) > 0.00001) {
                        throw new BusinessException(
                            "Barang \"{$entryItem->item_name}\" bertipe COUNT ({$entryItem->unit}) harus berupa bilangan bulat positif.",
                            422,
                            'INVALID_COUNT_QUANTITY'
                        );
                    }

                    $processedItemIds[] = (string) $entryItem->id;
                    $itemEventId = $baseEventId . ':' . $entryItem->id;

                    $existingByEvent = QuantityLog::where('client_event_id', $itemEventId)->first();
                    if ($existingByEvent) {
                        $lastLog = $existingByEvent;
                        $allWarnings = array_merge($allWarnings, $this->evaluateCrossStepWarnings($session, $checkpoint, $entryItem));
                        continue;
                    }

                    $previousLogs = QuantityLog::where('report_id', $report->id)
                        ->whereNull('discharge_session_id')
                        ->where('packing_list_item_id', $entryItem->id)
                        ->whereNull('voided_at')
                        ->get();

                    if ($previousLogs->count() === 1 && abs((float) $previousLogs->first()->quantity - $entryQty) < 0.0005) {
                        $lastLog = $previousLogs->first();
                        $allWarnings = array_merge($allWarnings, $this->evaluateCrossStepWarnings($session, $checkpoint, $entryItem));
                        if ($unitWarn = $this->evaluateMovementUnitMismatchWarning($movement, (string) $entryItem->unit, $entryItem)) {
                            $allWarnings[] = $unitWarn;
                        }
                        continue;
                    }

                    foreach ($previousLogs as $prev) {
                        $prev->update([
                            'voided_at'   => $now,
                            'void_reason' => 'Superseded by updated multi-item report submission',
                        ]);
                    }

                    $lastLog = QuantityLog::create([
                        'shipping_session_id'   => $session->id,
                        'session_checkpoint_id' => $checkpoint->id,
                        'movement_id'           => $movement?->id,
                        'packing_list_item_id'  => $entryItem->id,
                        'report_id'             => $report->id,
                        'action_key'            => $effectiveAction,
                        'quantity'              => $entryQty,
                        'unit'                  => $entryItem->unit,
                        'client_event_id'       => $itemEventId,
                        'reported_by'           => $reportedBy,
                        'reported_at'           => $now,
                    ]);

                    $allWarnings = array_merge($allWarnings, $this->evaluateCrossStepWarnings($session, $checkpoint, $entryItem));
                    if ($unitWarn = $this->evaluateMovementUnitMismatchWarning($movement, (string) $entryItem->unit, $entryItem)) {
                        $allWarnings[] = $unitWarn;
                    }
                }

                // Void logs for items that were removed from this report's multi-item list
                if (!empty($processedItemIds)) {
                    QuantityLog::where('report_id', $report->id)
                        ->whereNull('discharge_session_id')
                        ->whereNull('voided_at')
                        ->whereNotIn('packing_list_item_id', $processedItemIds)
                        ->update([
                            'voided_at'   => $now,
                            'void_reason' => 'Removed from multi-item report submission',
                        ]);
                }

                return [
                    'log'      => $lastLog,
                    'warnings' => $allWarnings,
                ];
            }
        }

        // Resolve target packing_list_item
        $item = $this->resolvePackingListItem($activeItems, $fieldValues);

        // Validate quantity based on measure_type
        if (!is_numeric($rawQty)) {
            throw new BusinessException('Nilai kuantitas harus berupa angka yang valid.', 422);
        }

        $qty = (float) $rawQty;
        if ($qty <= 0) {
            throw new BusinessException('Kuantitas yang dilaporkan harus lebih besar dari 0.', 422);
        }

        if ($item->measure_type === PackingListItem::MEASURE_COUNT && abs($qty - round($qty)) > 0.00001) {
            throw new BusinessException(
                "Barang \"{$item->item_name}\" bertipe COUNT ({$item->unit}) harus berupa bilangan bulat positif.",
                422,
                'INVALID_COUNT_QUANTITY'
            );
        }

        $effectiveAction = $detectedActionKey ?: 'operational';
        $effectiveEventId = $clientEventId && trim($clientEventId) !== ''
            ? trim($clientEventId)
            : sprintf('rpt:%s:%s:%s:%s', $report->id, $effectiveAction, $item->id, Str::ulid());

        // Idempotency check by client_event_id
        $existingByEvent = QuantityLog::where('client_event_id', $effectiveEventId)->first();
        if ($existingByEvent) {
            $warnings = $this->evaluateCrossStepWarnings($session, $checkpoint, $item);
            return ['log' => $existingByEvent, 'warnings' => $warnings];
        }

        // Void previous non-void non-session log(s) for same report + item (immutable correction)
        $previousLogs = QuantityLog::where('report_id', $report->id)
            ->whereNull('discharge_session_id')
            ->where('packing_list_item_id', $item->id)
            ->whereNull('voided_at')
            ->get();

        // If previous non-void log has identical quantity, reuse it without creating redundant void/log churn
        if ($previousLogs->count() === 1 && abs((float) $previousLogs->first()->quantity - $qty) < 0.0005) {
            $warnings = $this->evaluateCrossStepWarnings($session, $checkpoint, $item);
            if ($unitWarn = $this->evaluateMovementUnitMismatchWarning($movement, (string) $item->unit, $item)) {
                $warnings[] = $unitWarn;
            }
            return ['log' => $previousLogs->first(), 'warnings' => $warnings];
        }

        $now = now();
        foreach ($previousLogs as $prev) {
            $prev->update([
                'voided_at'   => $now,
                'void_reason' => 'Superseded by updated report submission',
            ]);
        }

        $log = QuantityLog::create([
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $checkpoint->id,
            'movement_id'           => $movement?->id,
            'packing_list_item_id'  => $item->id,
            'report_id'             => $report->id,
            'action_key'            => $effectiveAction,
            'quantity'              => $qty,
            'unit'                  => $item->unit,
            'client_event_id'       => $effectiveEventId,
            'reported_by'           => $reportedBy,
            'reported_at'           => $now,
        ]);

        $warnings = $this->evaluateCrossStepWarnings($session, $checkpoint, $item);
        if ($unitWarn = $this->evaluateMovementUnitMismatchWarning($movement, (string) $item->unit, $item)) {
            $warnings[] = $unitWarn;
        }

        return [
            'log'      => $log,
            'warnings' => $warnings,
        ];
    }

    /**
     * Compute complete packing list progress for a specific checkpoint (Step 1-4).
     */
    public function getCheckpointProgress(ShippingSession $session, SessionCheckpoint $checkpoint): array
    {
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        $tolerance = (float) config('packing_list.quantity_tolerance_percent', 0.5);

        $items = PackingListItem::where('shipping_session_id', $session->id)
            ->where(function ($q) use ($checkpoint) {
                $q->where('is_active', true)
                    ->orWhereHas('quantityLogs', fn ($lq) => $lq
                        ->where('session_checkpoint_id', $checkpoint->id)
                        ->whereNull('voided_at'));
            })
            ->orderBy('line_no')
            ->get();

        // Finalized quantity sums at current checkpoint per packing_list_item_id
        // Only counts non-session logs OR logs belonging to CLOSED (non-voided) discharge sessions.
        $finalizedFilter = static function ($q): void {
            $q->whereNull('discharge_session_id')
                ->orWhereHas('dischargeSession', static function ($sq): void {
                    $sq->where('status', 'CLOSED')->whereNull('voided_at');
                });
        };

        $rawDoneLogs = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->whereNull('voided_at')
            ->whereNotNull('packing_list_item_id')
            ->where($finalizedFilter)
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->get(['id', 'report_id', 'discharge_session_id', 'packing_list_item_id', 'quantity']);

        $seenReportItems = [];
        $doneByItem = collect();
        foreach ($rawDoneLogs as $dl) {
            $itemId = (string) $dl->packing_list_item_id;
            if ($dl->discharge_session_id === null && $dl->report_id !== null) {
                $dedupKey = $dl->report_id . ':' . $itemId;
                if (isset($seenReportItems[$dedupKey])) {
                    continue;
                }
                $seenReportItems[$dedupKey] = true;
            }
            $doneByItem[$itemId] = ($doneByItem[$itemId] ?? 0.0) + (float) $dl->quantity;
        }

        // In-progress quantity sums from OPEN (unclosed) discharge sessions.
        // Used to reserve capacity so concurrent PICs cannot over-allocate before sessions close.
        $inProgressByItem = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->whereNull('voided_at')
            ->whereNotNull('packing_list_item_id')
            ->whereHas('dischargeSession', static function ($sq): void {
                $sq->where('status', 'OPEN')->whereNull('voided_at');
            })
            ->select('packing_list_item_id', DB::raw('SUM(quantity) as total_in_progress'))
            ->groupBy('packing_list_item_id')
            ->pluck('total_in_progress', 'packing_list_item_id')
            ->map(fn ($v) => (float) $v);

        // Previous step cumulative finalized done per item (when sequence > 1)
        $prevDoneByItem = collect();
        if ($sequence > 1) {
            $prevCheckpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
                ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $sequence - 1))
                ->first();

            if ($prevCheckpoint) {
                $prevDoneByItem = QuantityLog::where('shipping_session_id', $session->id)
                    ->where('session_checkpoint_id', $prevCheckpoint->id)
                    ->whereNull('voided_at')
                    ->whereNotNull('packing_list_item_id')
                    ->where($finalizedFilter)
                    ->select('packing_list_item_id', DB::raw('SUM(quantity) as total_done'))
                    ->groupBy('packing_list_item_id')
                    ->pluck('total_done', 'packing_list_item_id')
                    ->map(fn ($v) => (float) $v);
            }
        }

        $warnings = [];
        $itemRows = [];
        $activeForOverall = [];

        foreach ($items as $item) {
            $total = (float) $item->total_quantity;
            $done = (float) ($doneByItem->get($item->id) ?? 0.0);
            $inProgress = (float) ($inProgressByItem->get($item->id) ?? 0.0);
            $remaining = max($total - $done, 0.0);
            $available = max($total - ($done + $inProgress), 0.0);
            $percent = $total > 0 ? round(($done / $total) * 100.0, 2) : 0.0;
            $isOver100 = $percent > 100.0;
            $isWithinTolerance = $percent >= (100.0 - $tolerance) && !$isOver100;

            $badge = $this->resolveStatusBadge($percent, $tolerance);

            $exceedsPrev = false;
            $prevDone = null;
            if ($sequence > 1 && $done > 0) {
                $prevDone = (float) ($prevDoneByItem->get($item->id) ?? 0.0);
                if ($done > $prevDone + 0.0005) {
                    $exceedsPrev = true;
                    $warnings[] = [
                        'code'                 => 'exceeds_previous_step',
                        'packing_list_item_id' => (string) $item->id,
                        'item_name'            => $item->item_name,
                        'current_step'         => $sequence,
                        'current_done'         => round($done, 3),
                        'previous_step'        => $sequence - 1,
                        'previous_done'        => round($prevDone, 3),
                        'unit'                 => $item->unit,
                        'message'              => "Jumlah kumulatif \"{$item->item_name}\" di Tahap {$sequence} ({$done} {$item->unit}) melebihi Tahap " . ($sequence - 1) . " ({$prevDone} {$item->unit}).",
                    ];
                }
            }

            if ($isOver100) {
                $warnings[] = [
                    'code'                 => 'over_100_percent',
                    'packing_list_item_id' => (string) $item->id,
                    'item_name'            => $item->item_name,
                    'percentage'           => $percent,
                    'message'              => "Progres \"{$item->item_name}\" melebihi 100% ({$percent}%).",
                ];
            }

            $row = [
                'id'                    => (string) $item->id,
                'line_no'               => (int) $item->line_no,
                'item_name'             => $item->item_name,
                'marks_number'          => $item->marks_number,
                'measure_type'          => $item->measure_type,
                'unit'                  => $item->unit,
                'is_active'             => (bool) $item->is_active,
                'total_quantity'        => round($total, 3),
                'done_quantity'         => round($done, 3),
                'in_progress_quantity'  => round($inProgress, 3),
                'remaining_quantity'    => round($remaining, 3),
                'available_quantity'    => round($available, 3),
                'percentage'            => $percent,
                'is_over_100'           => $isOver100,
                'is_within_tolerance'   => $isWithinTolerance,
                'status_badge'          => $badge,
                'exceeds_previous_step' => $exceedsPrev,
                'previous_step_done'    => $prevDone !== null ? round($prevDone, 3) : null,
            ];

            $itemRows[] = $row;
            if ($item->is_active) {
                $activeForOverall[] = $row;
            }
        }

        // Fallback to session_units (matches MovementService::getPackingListItemsForSession used by mobile)
        if ($items->isEmpty()) {
            $sessionUnits = SessionUnit::where('shipping_session_id', $session->id)->get();
            if ($sessionUnits->isNotEmpty()) {
                $unitLabel = trim((string) ($session->unit ?? 'UNIT')) ?: 'UNIT';
                $measureType = $this->inferMeasureType($unitLabel, null);
                $unlinkedDone = (float) QuantityLog::where('shipping_session_id', $session->id)
                    ->where('session_checkpoint_id', $checkpoint->id)
                    ->whereNull('voided_at')
                    ->whereNull('packing_list_item_id')
                    ->where($finalizedFilter)
                    ->sum('quantity');

                if ($unlinkedDone <= 0) {
                    $stageQtyField = match ($sequence) {
                        1 => 'jumlah_dipindah_sesi',
                        2 => 'jumlah_didischarge_sesi',
                        3 => 'quantity_moved',
                        4 => 'jumlah_diterima',
                        default => null,
                    };
                    $reportsAtCp = Report::where('session_checkpoint_id', $checkpoint->id)
                        ->whereNotNull('movement_id')
                        ->with('values.templateField')
                        ->get();
                    foreach ($reportsAtCp as $rep) {
                        $valQty = null;
                        if ($stageQtyField !== null) {
                            $matchedVal = $rep->values->first(
                                fn ($v) => ($v->field_key ?? $v->templateField?->field_key) === $stageQtyField
                            );
                            if ($matchedVal && is_numeric($matchedVal->value)) {
                                $valQty = (float) $matchedVal->value;
                            }
                        }
                        if ($valQty === null && $rep->moved_quantity !== null && (float) $rep->moved_quantity > 0) {
                            $valQty = (float) $rep->moved_quantity;
                        }
                        if ($valQty !== null && $valQty > 0) {
                            $unlinkedDone += $valQty;
                        }
                    }
                }

                foreach ($sessionUnits as $idx => $u) {
                    $total = (float) $u->quantity;
                    $done = ($sessionUnits->count() === 1) ? $unlinkedDone : 0.0;
                    $remaining = max($total - $done, 0.0);
                    $percent = $total > 0 ? round(($done / $total) * 100.0, 2) : 0.0;
                    $isOver100 = $percent > 100.0;
                    $isWithinTolerance = $percent >= (100.0 - $tolerance) && !$isOver100;

                    $row = [
                        'id'                    => (string) $u->id,
                        'line_no'               => $idx + 1,
                        'item_name'             => $u->unit_name,
                        'measure_type'          => $measureType,
                        'unit'                  => $unitLabel,
                        'is_active'             => true,
                        'total_quantity'        => round($total, 3),
                        'done_quantity'         => round($done, 3),
                        'remaining_quantity'    => round($remaining, 3),
                        'percentage'            => $percent,
                        'is_over_100'           => $isOver100,
                        'is_within_tolerance'   => $isWithinTolerance,
                        'status_badge'          => $this->resolveStatusBadge($percent, $tolerance),
                        'exceeds_previous_step' => false,
                        'previous_step_done'    => null,
                    ];

                    $itemRows[] = $row;
                    $activeForOverall[] = $row;
                }
            }
        }

        // Overall formula (Decision 5)
        $overall = $this->computeOverall($activeForOverall, $tolerance);

        // Per-movement progress (Decision 5 + Stage 3 unit matching & exceeds_allocated_quantity warnings)
        $movementRows = $this->computeMovementProgress($session, $checkpoint, $sequence, $warnings);

        // Lightweight per-armada cargo manifest for Step 2 (from Step 1 Tongkang) and Step 4 (from Step 3 Truck)
        $movementManifests = $this->computeMovementManifests(
            $session,
            $checkpoint,
            $prevCheckpoint ?? null,
            $sequence,
            $finalizedFilter,
        );

        $stageConfig = config("packing_list.stage_quantity_fields.{$sequence}", []);

        return [
            'session_id'          => (string) $session->id,
            'checkpoint_id'       => (string) $checkpoint->id,
            'checkpoint_sequence' => $sequence,
            'stage_label'         => $stageConfig['label'] ?? ('Tahap ' . $sequence),
            'action_key'          => $stageConfig['action_key'] ?? null,
            'field_key'           => $stageConfig['field_key'] ?? null,
            'cargo_type'          => $session->cargo_type ?? PackingListItem::MEASURE_COUNT,
            'tolerance_percent'   => $tolerance,
            'overall'             => $overall,
            'items'               => $itemRows,
            'movements'           => $movementRows,
            'movement_manifests'  => $movementManifests,
            'warnings'            => $warnings,
        ];
    }

    /**
     * Build lightweight per-movement cargo manifest for Step 2 (inherited from Step 1 Tongkang)
     * and Step 4 (inherited from Step 3 Truck). Returns an empty array for Step 1 & Step 3.
     *
     * Used as a soft default filter in mobile pickers to prevent cross-armada human error
     * without blocking edge cases where an item needs fallback selection.
     *
     * @return array<string, array<string, array{loaded_quantity: float, discharged_quantity: float, remaining_quantity: float}>>
     */
    private function computeMovementManifests(
        ShippingSession $session,
        SessionCheckpoint $currentCheckpoint,
        ?SessionCheckpoint $prevCheckpoint,
        int $sequence,
        callable $finalizedFilter,
    ): array {
        if (!in_array($sequence, [2, 4], true) || $prevCheckpoint === null) {
            return [];
        }

        // 1. Finalized quantities loaded onto each movement at the paired previous step (Step 1 -> 2, Step 3 -> 4)
        $prevLogs = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $prevCheckpoint->id)
            ->whereNull('voided_at')
            ->whereNotNull('movement_id')
            ->whereNotNull('packing_list_item_id')
            ->where($finalizedFilter)
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->get(['id', 'movement_id', 'report_id', 'discharge_session_id', 'packing_list_item_id', 'quantity']);

        if ($prevLogs->isEmpty()) {
            return [];
        }

        $seenPrev = [];
        $loadedByMovement = [];
        foreach ($prevLogs as $log) {
            $movId = (string) $log->movement_id;
            $itemId = (string) $log->packing_list_item_id;
            if ($log->discharge_session_id === null && $log->report_id !== null) {
                $dedupKey = $log->report_id . ':' . $movId . ':' . $itemId;
                if (isset($seenPrev[$dedupKey])) {
                    continue;
                }
                $seenPrev[$dedupKey] = true;
            }
            $loadedByMovement[$movId][$itemId] = ($loadedByMovement[$movId][$itemId] ?? 0.0) + (float) $log->quantity;
        }

        if (empty($loadedByMovement)) {
            return [];
        }

        // 2. Quantities already discharged/received (finalized OR open session) per movement at current step
        $currentLogs = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $currentCheckpoint->id)
            ->whereNull('voided_at')
            ->whereNotNull('movement_id')
            ->whereNotNull('packing_list_item_id')
            ->where(static function ($q): void {
                $q->whereNull('discharge_session_id')
                    ->orWhereHas('dischargeSession', static function ($sq): void {
                        $sq->whereIn('status', ['CLOSED', 'OPEN'])->whereNull('voided_at');
                    });
            })
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->get(['id', 'movement_id', 'report_id', 'discharge_session_id', 'packing_list_item_id', 'quantity']);

        $seenCurr = [];
        $usedByMovement = [];
        foreach ($currentLogs as $log) {
            $movId = (string) $log->movement_id;
            $itemId = (string) $log->packing_list_item_id;
            if ($log->discharge_session_id === null && $log->report_id !== null) {
                $dedupKey = $log->report_id . ':' . $movId . ':' . $itemId;
                if (isset($seenCurr[$dedupKey])) {
                    continue;
                }
                $seenCurr[$dedupKey] = true;
            }
            $usedByMovement[$movId][$itemId] = ($usedByMovement[$movId][$itemId] ?? 0.0) + (float) $log->quantity;
        }

        $manifests = [];
        foreach ($loadedByMovement as $movId => $itemsMap) {
            foreach ($itemsMap as $itemId => $loadedQty) {
                if ($loadedQty <= 0) {
                    continue;
                }
                $usedQty = (float) ($usedByMovement[$movId][$itemId] ?? 0.0);
                $manifests[$movId][$itemId] = [
                    'loaded_quantity'     => round($loadedQty, 3),
                    'discharged_quantity' => round($usedQty, 3),
                    'remaining_quantity'  => round(max(0.0, $loadedQty - $usedQty), 3),
                ];
            }
        }

        return $manifests;
    }

    /**
     * Allocation summary for Add Armada form (Decision 7a).
     * When checkpoint is Step 3/4, compares against Step 3 truck allocations (NOT Step 1 Tongkang);
     * never sums allocations across different units (returns allocated_by_unit for mixed-unit sessions),
     * and computes remaining_to_load per item (= Step 2 discharged - Step 3 loaded; falls back to total_quantity if Step 2 is empty).
     */
    public function getAllocationSummary(ShippingSession $session, ?SessionCheckpoint $checkpoint = null): array
    {
        $activeItems = PackingListItem::where('shipping_session_id', $session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        $distinctNormUnits = $activeItems
            ->map(fn ($i) => $this->normalizeUnit($i->unit) ?? strtoupper(trim((string) $i->unit)))
            ->unique()
            ->values();

        $isMixedUnit = $distinctNormUnits->count() > 1;
        $isSingleUnit = $distinctNormUnits->count() === 1;
        $primaryUnit = $activeItems->first()?->unit ?? ($session->unit ?: 'UNIT');
        $primaryNormUnit = $this->normalizeUnit($primaryUnit) ?? strtoupper(trim((string) $primaryUnit));

        $targetSequence = 1;
        if ($checkpoint !== null) {
            $checkpoint->loadMissing('checkpoint');
            $seq = (int) ($checkpoint->checkpoint?->sequence ?? 1);
            $targetSequence = $seq >= 3 ? 3 : 1;
        }

        // Sum non-CANCELLED movements on the target stage grouped by canonical unit (NEVER sum across different units)
        $targetCheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $targetSequence))
            ->pluck('id');

        $targetMovements = Movement::whereIn('session_checkpoint_id', $targetCheckpointIds)
            ->where('status', '!=', MovementStatus::CANCELLED->value)
            ->whereNotNull('allocated_quantity')
            ->get();

        $allocatedByNormUnit = [];
        foreach ($targetMovements as $mov) {
            $movUnitRaw = ($mov->allocated_unit !== null && trim((string) $mov->allocated_unit) !== '')
                ? trim((string) $mov->allocated_unit)
                : $primaryUnit;
            $movNormUnit = $this->normalizeUnit($movUnitRaw) ?? strtoupper($movUnitRaw);
            if (!isset($allocatedByNormUnit[$movNormUnit])) {
                $allocatedByNormUnit[$movNormUnit] = [
                    'unit'     => $movUnitRaw,
                    'quantity' => 0.0,
                ];
            }
            $allocatedByNormUnit[$movNormUnit]['quantity'] += (float) $mov->allocated_quantity;
        }

        // Group packing list totals per canonical unit
        $plannedByNormUnit = [];
        foreach ($activeItems as $item) {
            $itemUnitRaw = trim((string) $item->unit);
            $itemNormUnit = $this->normalizeUnit($itemUnitRaw) ?? strtoupper($itemUnitRaw);
            if (!isset($plannedByNormUnit[$itemNormUnit])) {
                $plannedByNormUnit[$itemNormUnit] = [
                    'unit'     => $itemUnitRaw,
                    'quantity' => 0.0,
                ];
            }
            $plannedByNormUnit[$itemNormUnit]['quantity'] += (float) $item->total_quantity;
        }

        $allNormUnits = collect(array_keys($plannedByNormUnit))
            ->merge(array_keys($allocatedByNormUnit))
            ->unique()
            ->values();

        $allocatedByUnitList = $allNormUnits->map(function (string $normUnit) use ($plannedByNormUnit, $allocatedByNormUnit) {
            $unitLabel = $plannedByNormUnit[$normUnit]['unit'] ?? $allocatedByNormUnit[$normUnit]['unit'] ?? $normUnit;
            $planned = (float) ($plannedByNormUnit[$normUnit]['quantity'] ?? 0.0);
            $allocated = (float) ($allocatedByNormUnit[$normUnit]['quantity'] ?? 0.0);
            return [
                'unit'                  => $unitLabel,
                'normalized_unit'       => $normUnit,
                'total_packing_list'    => round($planned, 3),
                'allocated_quantity'    => round($allocated, 3),
                'remaining_unallocated' => round(max($planned - $allocated, 0.0), 3),
            ];
        })->values()->all();

        // Step 2 discharged & Step 3 loaded quantities per item (non-void quantity_logs) for remaining_to_load
        $step2CheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 2))
            ->pluck('id');
        $step3CheckpointIds = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 3))
            ->pluck('id');

        $step2ByItem = QuantityLog::where('shipping_session_id', $session->id)
            ->whereIn('session_checkpoint_id', $step2CheckpointIds)
            ->whereNotNull('packing_list_item_id')
            ->whereNull('voided_at')
            ->selectRaw('packing_list_item_id, SUM(quantity) as total_qty')
            ->groupBy('packing_list_item_id')
            ->pluck('total_qty', 'packing_list_item_id');

        $step3ByItem = QuantityLog::where('shipping_session_id', $session->id)
            ->whereIn('session_checkpoint_id', $step3CheckpointIds)
            ->whereNotNull('packing_list_item_id')
            ->whereNull('voided_at')
            ->selectRaw('packing_list_item_id, SUM(quantity) as total_qty')
            ->groupBy('packing_list_item_id')
            ->pluck('total_qty', 'packing_list_item_id');

        $itemsPayload = $activeItems->map(function ($i) use ($step2ByItem, $step3ByItem) {
            $id = (string) $i->id;
            $planned = (float) $i->total_quantity;
            $step2Discharged = (float) ($step2ByItem[$id] ?? 0.0);
            $step3Loaded = (float) ($step3ByItem[$id] ?? 0.0);
            $baseToLoad = $step2Discharged > 0.0 ? $step2Discharged : $planned;
            $remainingToLoad = max($baseToLoad - $step3Loaded, 0.0);

            return [
                'id'                => $id,
                'line_no'           => (int) $i->line_no,
                'item_name'         => $i->item_name,
                'marks_number'      => $i->marks_number,
                'total_quantity'    => round($planned, 3),
                'unit'              => $i->unit,
                'measure_type'      => $i->measure_type,
                'step2_discharged'  => round($step2Discharged, 3),
                'step3_loaded'      => round($step3Loaded, 3),
                'remaining_to_load' => round($remainingToLoad, 3),
            ];
        })->values()->all();

        // Scalar totals ONLY when single-unit (or no packing list items); null when mixed-unit to prevent cross-unit sums
        if ($isMixedUnit) {
            $totalPackingList = null;
            $allocatedTotal = null;
            $remainingUnallocated = null;
            $totalRemainingToLoad = null;
        } else {
            $totalPackingList = $isSingleUnit
                ? round((float) $activeItems->sum('total_quantity'), 3)
                : round((float) ($session->total_quantity ?? 0), 3);
            $allocatedTotal = round((float) ($allocatedByNormUnit[$primaryNormUnit]['quantity'] ?? 0.0), 3);
            $remainingUnallocated = round(max($totalPackingList - $allocatedTotal, 0.0), 3);
            $totalRemainingToLoad = $isSingleUnit
                ? round((float) collect($itemsPayload)->sum('remaining_to_load'), 3)
                : $remainingUnallocated;
        }

        return [
            'session_id'              => (string) $session->id,
            'checkpoint_sequence'     => $targetSequence,
            'cargo_type'              => $session->cargo_type ?? PackingListItem::MEASURE_COUNT,
            'unit'                    => $isMixedUnit ? null : $primaryUnit,
            'is_mixed_unit'           => $isMixedUnit,
            'total_packing_list'      => $totalPackingList,
            'allocated_quantity'      => $allocatedTotal,
            'remaining_unallocated'   => $remainingUnallocated,
            'total_remaining_to_load' => $totalRemainingToLoad,
            'allocated_by_unit'       => $allocatedByUnitList,
            'items'                   => $itemsPayload,
        ];
    }

    /**
     * Evaluate cross-step warning for a specific item at a checkpoint.
     *
     * @return array<int, array<string, mixed>>
     */
    private function evaluateCrossStepWarnings(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        PackingListItem $item,
    ): array {
        $checkpoint->loadMissing('checkpoint');
        $sequence = (int) ($checkpoint->checkpoint?->sequence ?? 1);
        if ($sequence <= 1) {
            return [];
        }

        $prevCheckpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', $sequence - 1))
            ->first();

        if (!$prevCheckpoint) {
            return [];
        }

        $currentDone = (float) QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->where('packing_list_item_id', $item->id)
            ->whereNull('voided_at')
            ->sum('quantity');

        $prevDone = (float) QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $prevCheckpoint->id)
            ->where('packing_list_item_id', $item->id)
            ->whereNull('voided_at')
            ->sum('quantity');

        if ($currentDone > $prevDone + 0.0005) {
            return [[
                'code'                 => 'exceeds_previous_step',
                'packing_list_item_id' => (string) $item->id,
                'item_name'            => $item->item_name,
                'current_step'         => $sequence,
                'current_done'         => round($currentDone, 3),
                'previous_step'        => $sequence - 1,
                'previous_done'        => round($prevDone, 3),
                'unit'                 => $item->unit,
                'message'              => "Jumlah kumulatif \"{$item->item_name}\" di Tahap {$sequence} ({$currentDone} {$item->unit}) melebihi Tahap " . ($sequence - 1) . " ({$prevDone} {$item->unit}).",
            ]];
        }

        return [];
    }

    private function resolvePackingListItem(Collection $activeItems, array $fieldValues): PackingListItem
    {
        $explicitId = $fieldValues['packing_list_item_id'] ?? null;
        if (is_string($explicitId) && trim($explicitId) !== '') {
            $found = $activeItems->first(fn (PackingListItem $i) => (string) $i->id === trim($explicitId));
            if ($found) {
                return $found;
            }
        }

        $explicitVal = $fieldValues['packing_list_item'] ?? null;
        if (is_string($explicitVal) && trim($explicitVal) !== '') {
            $norm = strtolower(trim($explicitVal));
            // Match by ID, marks_number, exact item_name, or label prefix ("marks — item_name (qty unit)")
            $found = $activeItems->first(function (PackingListItem $i) use ($norm) {
                $nameNorm = strtolower(trim($i->item_name));
                $marksNorm = strtolower(trim((string) ($i->marks_number ?? '')));
                if (strtolower((string) $i->id) === $norm || $nameNorm === $norm || str_starts_with($norm, $nameNorm . ' (')) {
                    return true;
                }
                if ($marksNorm !== '') {
                    return $marksNorm === $norm
                        || str_starts_with($norm, $marksNorm . ' (')
                        || str_starts_with($norm, $marksNorm . ' — ')
                        || str_starts_with($norm, $marksNorm . ' - ');
                }
                return false;
            });
            if ($found) {
                return $found;
            }

            if ($activeItems->count() === 1) {
                return $activeItems->first();
            }

            throw new BusinessException(
                "Barang \"{$explicitVal}\" tidak ditemukan pada packing list aktif sesi ini.",
                422,
                'INVALID_PACKING_LIST_ITEM'
            );
        }

        if ($activeItems->count() === 1) {
            return $activeItems->first();
        }

        throw new BusinessException(
            'Pilih barang dari packing list wajib diisi karena sesi memiliki lebih dari satu barang.',
            422,
            'PACKING_LIST_ITEM_REQUIRED'
        );
    }

    private function computeOverall(array $activeRows, float $tolerance): array
    {
        if (empty($activeRows)) {
            return [
                'calculation_mode'    => 'empty',
                'total_quantity'      => 0.0,
                'done_quantity'       => 0.0,
                'remaining_quantity'  => 0.0,
                'unit'                => null,
                'percentage'          => 0.0,
                'is_over_100'         => false,
                'is_within_tolerance' => false,
                'status_badge'        => 'Belum Dimulai',
            ];
        }

        $units = collect($activeRows)
            ->map(fn ($r) => strtoupper(trim((string) $r['unit'])))
            ->unique()
            ->values();

        if ($units->count() === 1) {
            $sumTotal = collect($activeRows)->sum('total_quantity');
            $sumDone = collect($activeRows)->sum('done_quantity');
            $sumRem = max($sumTotal - $sumDone, 0.0);
            $pct = $sumTotal > 0 ? round(($sumDone / $sumTotal) * 100.0, 2) : 0.0;
            $isOver100 = $pct > 100.0;

            return [
                'calculation_mode'    => 'single_unit',
                'total_quantity'      => round($sumTotal, 3),
                'done_quantity'       => round($sumDone, 3),
                'remaining_quantity'  => round($sumRem, 3),
                'unit'                => $activeRows[0]['unit'],
                'percentage'          => $pct,
                'is_over_100'         => $isOver100,
                'is_within_tolerance' => $pct >= (100.0 - $tolerance) && !$isOver100,
                'status_badge'        => $this->resolveStatusBadge($pct, $tolerance),
            ];
        }

        // Mixed units: average of per-item percentages capped at 100% each
        $cappedSum = collect($activeRows)->sum(fn ($r) => min((float) $r['percentage'], 100.0));
        $avgPct = round($cappedSum / count($activeRows), 2);
        $anyOver100 = collect($activeRows)->contains(fn ($r) => (bool) $r['is_over_100']);

        return [
            'calculation_mode'    => 'mixed_unit_average',
            'total_quantity'      => null,
            'done_quantity'       => null,
            'remaining_quantity'  => null,
            'unit'                => null,
            'percentage'          => $avgPct,
            'is_over_100'         => $anyOver100,
            'is_within_tolerance' => $avgPct >= (100.0 - $tolerance) && !$anyOver100,
            'status_badge'        => $this->resolveStatusBadge($avgPct, $tolerance),
        ];
    }

    /**
     * Normalize a unit string using case-insensitive aliases from config/packing_list.php
     * (e.g. TON, TONS, MT, METRIC TON -> MT).
     */
    public function normalizeUnit(?string $unit): ?string
    {
        if ($unit === null) {
            return null;
        }
        $clean = strtoupper(trim($unit));
        if ($clean === '' || $clean === '-') {
            return null;
        }

        $aliases = config('packing_list.unit_aliases', [
            'TON'         => 'MT',
            'TONS'        => 'MT',
            'MT'          => 'MT',
            'METRIC TON'  => 'MT',
            'METRIC TONS' => 'MT',
        ]);

        return $aliases[$clean] ?? $clean;
    }

    /**
     * Manually override measure_type (COUNT|BULK) for a specific packing list item.
     * Sets measure_type_override = true so subsequent document syncs preserve it.
     */
    public function overrideMeasureType(PackingListItem $item, string $measureType): PackingListItem
    {
        $normalized = strtoupper(trim($measureType));
        if (!in_array($normalized, [PackingListItem::MEASURE_COUNT, PackingListItem::MEASURE_BULK], true)) {
            throw new BusinessException('measure_type harus berupa COUNT atau BULK.', 422);
        }

        $item->update([
            'measure_type'          => $normalized,
            'measure_type_override' => true,
        ]);

        $item->loadMissing('shippingSession');
        if ($item->shippingSession) {
            $this->refreshSessionCargoType($item->shippingSession);
        }

        return $item->fresh();
    }

    private function computeMovementProgress(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        int $sequence,
        array &$warnings = [],
    ): array {
        $movements = $this->movementService->resolveMovementsForCheckpoint($session, $checkpoint);
        $movements->loadMissing('parentMovement');

        // Load all non-void logs per movement with their units for unit-safe aggregation
        $allMovementLogs = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $checkpoint->id)
            ->whereNull('voided_at')
            ->whereNotNull('movement_id')
            ->orderByDesc('reported_at')
            ->orderByDesc('id')
            ->get(['id', 'report_id', 'discharge_session_id', 'packing_list_item_id', 'movement_id', 'quantity', 'unit']);

        $seenMovReportItems = [];
        $rawLogs = $allMovementLogs->filter(function ($log) use (&$seenMovReportItems) {
            if ($log->discharge_session_id === null && $log->report_id !== null && $log->packing_list_item_id !== null) {
                $dedupKey = $log->report_id . ':' . $log->packing_list_item_id;
                if (isset($seenMovReportItems[$dedupKey])) {
                    return false;
                }
                $seenMovReportItems[$dedupKey] = true;
            }
            return true;
        });

        // Build per-movement breakdown keyed by normalized unit: [movement_id][norm_unit] => ['unit' => display, 'quantity' => sum]
        $unitsByMovement = [];
        foreach ($rawLogs as $log) {
            $mid = (string) $log->movement_id;
            $displayUnit = trim((string) $log->unit) !== '' ? trim((string) $log->unit) : 'UNIT';
            $normUnit = $this->normalizeUnit($displayUnit) ?? strtoupper($displayUnit);

            if (!isset($unitsByMovement[$mid][$normUnit])) {
                $unitsByMovement[$mid][$normUnit] = [
                    'unit'            => $displayUnit,
                    'normalized_unit' => $normUnit,
                    'quantity'        => 0.0,
                ];
            }
            $unitsByMovement[$mid][$normUnit]['quantity'] += (float) $log->quantity;
        }

        // Fallback when no QuantityLogs exist (e.g. session without packing_list_items):
        // derive reported quantity from the movement's Report field values / moved_quantity.
        $stageQtyField = match ($sequence) {
            1 => 'jumlah_dipindah_sesi',
            2 => 'jumlah_didischarge_sesi',
            3 => 'quantity_moved',
            4 => 'jumlah_diterima',
            default => null,
        };
        $movementIdsWithoutLogs = $movements
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->filter(fn ($mid) => empty($unitsByMovement[$mid]))
            ->values()
            ->all();
        if (!empty($movementIdsWithoutLogs)) {
            $fallbackReports = Report::where('session_checkpoint_id', $checkpoint->id)
                ->whereIn('movement_id', $movementIdsWithoutLogs)
                ->with('values.templateField')
                ->get()
                ->keyBy(fn ($r) => (string) $r->movement_id);

            foreach ($movements as $mov) {
                $mid = (string) $mov->id;
                if (!empty($unitsByMovement[$mid])) {
                    continue;
                }
                $rep = $fallbackReports->get($mid);
                if (!$rep) {
                    continue;
                }
                $valQty = null;
                if ($stageQtyField !== null) {
                    $matchedVal = $rep->values->first(
                        fn ($v) => ($v->field_key ?? $v->templateField?->field_key) === $stageQtyField
                    );
                    if ($matchedVal && is_numeric($matchedVal->value)) {
                        $valQty = (float) $matchedVal->value;
                    }
                }
                if ($valQty === null && $rep->moved_quantity !== null && (float) $rep->moved_quantity > 0) {
                    $valQty = (float) $rep->moved_quantity;
                }
                if ($valQty !== null && $valQty > 0) {
                    $displayUnit = trim((string) ($mov->allocated_unit ?: ($session->unit ?? 'UNIT'))) ?: 'UNIT';
                    $normUnit = $this->normalizeUnit($displayUnit) ?? strtoupper($displayUnit);
                    $unitsByMovement[$mid][$normUnit] = [
                        'unit'            => $displayUnit,
                        'normalized_unit' => $normUnit,
                        'quantity'        => $valQty,
                    ];
                }
            }
        }

        // Precompute sum of child truck logs grouped by [parent_movement_id][norm_unit]
        $reportedByParentAndUnit = [];
        foreach ($movements as $mov) {
            if ($mov->parent_movement_id) {
                $pid = (string) $mov->parent_movement_id;
                foreach (($unitsByMovement[(string) $mov->id] ?? []) as $normUnit => $entry) {
                    $reportedByParentAndUnit[$pid][$normUnit] = ($reportedByParentAndUnit[$pid][$normUnit] ?? 0.0)
                        + (float) $entry['quantity'];
                }
            }
        }

        $warnedParentIds = [];
        $rows = [];
        foreach ($movements as $mov) {
            $mid = (string) $mov->id;
            $isTruck = $sequence >= 3 || $mov->movement_type === MovementType::HAULING;
            $allocQty = $mov->allocated_quantity !== null ? (float) $mov->allocated_quantity : null;
            $allocUnitRaw = ($mov->allocated_unit !== null && trim((string) $mov->allocated_unit) !== '')
                ? trim((string) $mov->allocated_unit)
                : null;
            $normAllocUnit = $this->normalizeUnit($allocUnitRaw);

            $movUnitMap = $unitsByMovement[$mid] ?? [];
            $reportedByUnitList = collect($movUnitMap)
                ->map(fn ($e) => [
                    'unit'            => $e['unit'],
                    'normalized_unit' => $e['normalized_unit'],
                    'quantity'        => round((float) $e['quantity'], 3),
                ])
                ->values()
                ->all();

            $reported = null;
            $progressPct = null;
            $parentAllocQty = null;
            $parentAllocUnit = null;
            $parentTrucksReported = null;
            $parentProgressPct = null;
            $exceedsAlloc = false;

            if ($isTruck) {
                $parent = $mov->parentMovement;

                // Only compute legacy parent_* fields when this truck actually has a parent_movement_id.
                if ($parent) {
                    $parentUnitRaw = ($parent->allocated_unit !== null && trim((string) $parent->allocated_unit) !== '')
                        ? trim((string) $parent->allocated_unit)
                        : null;
                    $normParentUnit = $this->normalizeUnit($parentUnitRaw);
                    $parentAllocUnit = $parentUnitRaw;

                    if ($parent->allocated_quantity !== null && (float) $parent->allocated_quantity > 0 && $normParentUnit !== null) {
                        $pid = (string) $parent->id;
                        $parentAllocQty = round((float) $parent->allocated_quantity, 3);
                        $parentTrucksReported = round((float) ($reportedByParentAndUnit[$pid][$normParentUnit] ?? 0.0), 3);
                        $parentProgressPct = round(($parentTrucksReported / $parentAllocQty) * 100.0, 2);
                    }
                } else {
                    $normParentUnit = null;
                }

                // Truck reported_quantity & own allocation warning (never bound to parent Tongkang allocation).
                if ($normAllocUnit !== null) {
                    $reported = round((float) ($movUnitMap[$normAllocUnit]['quantity'] ?? 0.0), 3);
                    if ($allocQty !== null && $allocQty > 0) {
                        $progressPct = round(($reported / $allocQty) * 100.0, 2);
                        if ($reported > $allocQty + 0.0005) {
                            $exceedsAlloc = true;
                            $warnings[] = [
                                'code'               => 'exceeds_allocated_quantity',
                                'movement_id'        => $mid,
                                'movement_name'      => $mov->movement_name,
                                'reported_quantity'  => $reported,
                                'allocated_quantity' => round($allocQty, 3),
                                'unit'               => $allocUnitRaw,
                                'message'            => "Jumlah dilaporkan pada armada \"{$mov->movement_name}\" ({$reported} {$allocUnitRaw}) melebihi alokasi ({$allocQty} {$allocUnitRaw}).",
                            ];
                        }
                    }
                } elseif ($normParentUnit !== null) {
                    $reported = round((float) ($movUnitMap[$normParentUnit]['quantity'] ?? 0.0), 3);
                } elseif (count($reportedByUnitList) === 1) {
                    $reported = $reportedByUnitList[0]['quantity'];
                } elseif (empty($reportedByUnitList)) {
                    $reported = 0.0;
                }
            } else {
                // Tongkang / Transfer: only sum logs matching allocated_unit (via canonical alias)
                if ($normAllocUnit !== null) {
                    $reported = round((float) ($movUnitMap[$normAllocUnit]['quantity'] ?? 0.0), 3);
                    if ($allocQty !== null && $allocQty > 0) {
                        $progressPct = round(($reported / $allocQty) * 100.0, 2);
                        if ($reported > $allocQty + 0.0005) {
                            $exceedsAlloc = true;
                            $warnings[] = [
                                'code'               => 'exceeds_allocated_quantity',
                                'movement_id'        => $mid,
                                'movement_name'      => $mov->movement_name,
                                'reported_quantity'  => $reported,
                                'allocated_quantity' => round($allocQty, 3),
                                'unit'               => $allocUnitRaw,
                                'message'            => "Jumlah dilaporkan pada armada \"{$mov->movement_name}\" ({$reported} {$allocUnitRaw}) melebihi alokasi ({$allocQty} {$allocUnitRaw}).",
                            ];
                        }
                    }
                } else {
                    // allocated_unit is NULL -> no percentage; show per-unit breakdown
                    $progressPct = null;
                    if (count($reportedByUnitList) === 1) {
                        $reported = $reportedByUnitList[0]['quantity'];
                    } elseif (empty($reportedByUnitList)) {
                        $reported = 0.0;
                    } else {
                        $reported = null;
                    }
                }
            }

            $hasUnitMismatch = false;
            if ($normAllocUnit !== null && !empty($reportedByUnitList)) {
                foreach ($reportedByUnitList as $entry) {
                    if ($entry['normalized_unit'] !== $normAllocUnit) {
                        $hasUnitMismatch = true;
                        $warnings[] = [
                            'code'           => 'unit_mismatch',
                            'movement_id'    => $mid,
                            'movement_name'  => $mov->movement_name,
                            'allocated_unit' => $allocUnitRaw,
                            'logged_unit'    => $entry['unit'],
                            'quantity'       => $entry['quantity'],
                            'message'        => "Satuan log ({$entry['unit']}) pada armada \"{$mov->movement_name}\" berbeda dari satuan alokasi armada ({$allocUnitRaw}). Tidak dilakukan konversi satuan.",
                        ];
                    }
                }
            }

            $rows[] = [
                'id'                              => $mid,
                'movement_name'                   => $mov->movement_name,
                'movement_type'                   => $mov->movement_type instanceof \BackedEnum
                    ? $mov->movement_type->value
                    : (string) $mov->movement_type,
                'status'                          => $mov->status instanceof \BackedEnum
                    ? $mov->status->value
                    : (string) $mov->status,
                'parent_movement_id'              => $mov->parent_movement_id ? (string) $mov->parent_movement_id : null,
                'parent_movement_name'            => $mov->parentMovement?->movement_name,
                'allocated_quantity'              => $allocQty !== null ? round($allocQty, 3) : null,
                'allocated_unit'                  => $allocUnitRaw,
                'reported_quantity'               => $reported,
                'reported_by_unit'                => $reportedByUnitList,
                'unit'                            => $isTruck ? ($parentAllocUnit ?? $allocUnitRaw) : $allocUnitRaw,
                'progress_percent'                => $progressPct,
                'exceeds_allocated_quantity'      => $exceedsAlloc,
                'has_unit_mismatch'               => $hasUnitMismatch,
                'parent_allocated_quantity'       => $parentAllocQty,
                'parent_allocated_unit'           => $parentAllocUnit,
                'parent_trucks_reported_quantity' => $parentTrucksReported,
                'parent_progress_percent'         => $parentProgressPct,
                'allocation_locked'               => $this->isAllocationLocked($mov),
            ];
        }

        return $rows;
    }

    public function isAllocationLocked(Movement $movement): bool
    {
        if ($movement->quantityLogs()->whereNull('voided_at')->exists()) {
            return true;
        }

        if ($movement->dischargeProgressLogs()->exists()) {
            return true;
        }

        return $movement->reports()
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
    }

    private function resolveStatusBadge(float $percent, float $tolerance): string
    {
        if ($percent > 100.0) {
            return 'Melebihi 100%';
        }
        if ($percent >= 100.0) {
            return 'Selesai';
        }
        if ($percent >= (100.0 - $tolerance) && $percent > 0) {
            return 'Selesai (dalam toleransi)';
        }
        if ($percent > 0) {
            return 'Dalam Proses';
        }

        return 'Belum Dimulai';
    }

    public function evaluateMovementUnitMismatchWarning(
        ?Movement $movement,
        string $loggedUnit,
        ?PackingListItem $item = null,
    ): ?array {
        if (!$movement || $movement->allocated_unit === null || trim((string) $movement->allocated_unit) === '') {
            return null;
        }

        $allocUnitRaw = trim((string) $movement->allocated_unit);
        $loggedUnitRaw = trim($loggedUnit);
        if ($loggedUnitRaw === '') {
            return null;
        }

        $normAlloc = $this->normalizeUnit($allocUnitRaw);
        $normLogged = $this->normalizeUnit($loggedUnitRaw);

        if ($normAlloc !== null && $normLogged !== null && $normAlloc !== $normLogged) {
            return [
                'code'           => 'unit_mismatch',
                'movement_id'    => (string) $movement->id,
                'movement_name'  => $movement->movement_name,
                'allocated_unit' => $allocUnitRaw,
                'logged_unit'    => $loggedUnitRaw,
                'item_id'        => $item ? (string) $item->id : null,
                'item_name'      => $item?->item_name,
                'message'        => "Satuan barang yang dicatat ({$loggedUnitRaw}) berbeda dari satuan alokasi armada \"{$movement->movement_name}\" ({$allocUnitRaw}). Tidak dilakukan konversi satuan.",
            ];
        }

        return null;
    }

    public function inferMeasureType(string $unit, mixed $explicit): string
    {
        if (is_string($explicit) && in_array(strtoupper($explicit), [PackingListItem::MEASURE_COUNT, PackingListItem::MEASURE_BULK], true)) {
            return strtoupper($explicit);
        }

        $bulkUnits = config('packing_list.bulk_units', ['TON', 'MT', 'METRIC TON', 'KG', 'KGS', 'M3', 'CBM', 'LITER', 'L']);

        return in_array(strtoupper(trim($unit)), $bulkUnits, true)
            ? PackingListItem::MEASURE_BULK
            : PackingListItem::MEASURE_COUNT;
    }
}

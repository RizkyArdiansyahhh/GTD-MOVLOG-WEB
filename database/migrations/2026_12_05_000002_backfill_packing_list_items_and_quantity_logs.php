<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const BULK_UNITS = ['TON', 'MT', 'METRIC TON', 'KG', 'KGS', 'M3', 'CBM', 'LITER', 'L'];

    public function up(): void
    {
        $unparseableDocuments = [];
        $unbackfilledReportValues = [];
        $now = now();

        // 1. Backfill packing_list_items from Packing List documents with structured cargoDetail/items
        $packingDocs = DB::table('documents')
            ->join('document_types', 'documents.document_type_id', '=', 'document_types.id')
            ->whereRaw("LOWER(document_types.name) LIKE '%packing%'")
            ->whereNotNull('documents.shipping_session_id')
            ->select(
                'documents.id',
                'documents.shipping_session_id',
                'documents.document_data',
                'documents.file_name'
            )
            ->orderBy('documents.created_at')
            ->get();

        foreach ($packingDocs as $doc) {
            $data = is_string($doc->document_data)
                ? json_decode($doc->document_data, true)
                : (is_array($doc->document_data) ? $doc->document_data : null);

            $rawItems = null;
            if (is_array($data)) {
                if (!empty($data['cargoDetail']) && is_array($data['cargoDetail'])) {
                    $rawItems = $data['cargoDetail'];
                } elseif (!empty($data['items']) && is_array($data['items'])) {
                    $rawItems = $data['items'];
                }
            }

            if ($rawItems === null) {
                $unparseableDocuments[] = [
                    'document_id'         => $doc->id,
                    'shipping_session_id' => $doc->shipping_session_id,
                    'file_name'           => $doc->file_name,
                    'reason'              => 'document_data does not contain structured cargoDetail[] or items[] array',
                ];
                continue;
            }

            $sessionUnit = DB::table('shipping_sessions')
                ->where('id', $doc->shipping_session_id)
                ->value('unit');

            $lineNo = 0;
            foreach ($rawItems as $idx => $raw) {
                if (!is_array($raw)) {
                    $unparseableDocuments[] = [
                        'document_id'         => $doc->id,
                        'shipping_session_id' => $doc->shipping_session_id,
                        'line_index'          => $idx,
                        'reason'              => 'non-array item entry',
                    ];
                    continue;
                }

                $name = trim((string) ($raw['descriptionOfGoods'] ?? $raw['name'] ?? $raw['description'] ?? ''));
                $qtyRaw = $raw['quantityOfGoods'] ?? $raw['quantity'] ?? $raw['quantityOfPackage'] ?? null;
                $qty = is_numeric($qtyRaw) ? (float) $qtyRaw : 0.0;

                if ($name === '' || $qty <= 0) {
                    $unparseableDocuments[] = [
                        'document_id'         => $doc->id,
                        'shipping_session_id' => $doc->shipping_session_id,
                        'line_index'          => $idx,
                        'reason'              => 'missing item_name or non-positive total_quantity',
                    ];
                    continue;
                }

                $lineNo++;
                $unit = trim((string) ($raw['goodsUnitMeasurement'] ?? $raw['unit'] ?? $raw['packageUnitMeasurement'] ?? $sessionUnit ?? 'UNIT'));
                if ($unit === '' || $unit === '-') {
                    $unit = 'UNIT';
                }
                $measureType = $this->inferMeasureType($unit, $raw['measure_type'] ?? null);

                $existing = DB::table('packing_list_items')
                    ->where('shipping_session_id', $doc->shipping_session_id)
                    ->where('line_no', $lineNo)
                    ->first();

                if ($existing) {
                    DB::table('packing_list_items')
                        ->where('id', $existing->id)
                        ->update([
                            'source_document_id' => $doc->id,
                            'item_name'          => $name,
                            'total_quantity'     => $qty,
                            'unit'               => $unit,
                            'measure_type'       => $measureType,
                            'is_active'          => true,
                            'updated_at'         => $now,
                        ]);
                } else {
                    DB::table('packing_list_items')->insert([
                        'id'                  => strtolower((string) Str::ulid()),
                        'shipping_session_id' => $doc->shipping_session_id,
                        'source_document_id'  => $doc->id,
                        'line_no'             => $lineNo,
                        'item_name'           => $name,
                        'total_quantity'      => $qty,
                        'unit'                => $unit,
                        'measure_type'        => $measureType,
                        'is_active'           => true,
                        'created_at'          => $now,
                        'updated_at'          => $now,
                    ]);
                }
            }
        }

        // 2. Deterministic fallback from structured session_units for sessions with 0 parsed document items
        $sessions = DB::table('shipping_sessions')->get(['id', 'unit', 'cargo_type']);
        foreach ($sessions as $session) {
            $hasItems = DB::table('packing_list_items')
                ->where('shipping_session_id', $session->id)
                ->exists();

            if (!$hasItems) {
                $units = DB::table('session_units')
                    ->where('shipping_session_id', $session->id)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();

                $lineNo = 0;
                foreach ($units as $u) {
                    $qty = (float) ($u->quantity ?? 0);
                    $name = trim((string) ($u->unit_name ?? ''));
                    if ($name === '' || $qty <= 0) {
                        continue;
                    }
                    $lineNo++;
                    $unit = trim((string) ($session->unit ?? 'UNIT'));
                    if ($unit === '' || $unit === '-') {
                        $unit = 'UNIT';
                    }
                    $measureType = $this->inferMeasureType($unit, null);

                    DB::table('packing_list_items')->insert([
                        'id'                  => strtolower((string) Str::ulid()),
                        'shipping_session_id' => $session->id,
                        'source_document_id'  => null,
                        'line_no'             => $lineNo,
                        'item_name'           => $name,
                        'total_quantity'      => $qty,
                        'unit'                => $unit,
                        'measure_type'        => $measureType,
                        'is_active'           => true,
                        'created_at'          => $now,
                        'updated_at'          => $now,
                    ]);
                }
            }

            // Derive shipping_sessions.cargo_type from active packing_list_items if not yet set
            if ($session->cargo_type === null) {
                $measureTypes = DB::table('packing_list_items')
                    ->where('shipping_session_id', $session->id)
                    ->where('is_active', true)
                    ->distinct()
                    ->pluck('measure_type')
                    ->all();

                $derivedType = 'COUNT';
                if (count($measureTypes) === 1) {
                    $derivedType = $measureTypes[0];
                } elseif (in_array('BULK', $measureTypes, true) && !in_array('COUNT', $measureTypes, true)) {
                    $derivedType = 'BULK';
                } elseif (empty($measureTypes)) {
                    $derivedType = $this->inferMeasureType((string) ($session->unit ?? 'UNIT'), null);
                }

                DB::table('shipping_sessions')
                    ->where('id', $session->id)
                    ->update(['cargo_type' => $derivedType]);
            }
        }

        // 3. Backfill quantity_logs from unambiguous legacy report_values (quantity_moved, jumlah_dipindah_sesi, jumlah_didischarge_sesi, jumlah_diterima)
        $qtyValues = DB::table('report_values')
            ->join('template_fields', 'report_values.template_field_id', '=', 'template_fields.id')
            ->join('reports', 'report_values.report_id', '=', 'reports.id')
            ->join('session_checkpoints', 'reports.session_checkpoint_id', '=', 'session_checkpoints.id')
            ->whereIn('template_fields.field_key', [
                'quantity_moved',
                'jumlah_dipindah_sesi',
                'jumlah_didischarge_sesi',
                'jumlah_diterima',
            ])
            ->select(
                'report_values.id as rv_id',
                'report_values.report_id',
                'report_values.value',
                'report_values.created_at as rv_created_at',
                'template_fields.field_key',
                'template_fields.action_key',
                'reports.session_checkpoint_id',
                'reports.movement_id',
                'reports.created_by',
                'session_checkpoints.shipping_session_id'
            )
            ->orderBy('report_values.id')
            ->get();

        foreach ($qtyValues as $rv) {
            $clientEventId = 'backfill:rv:' . $rv->rv_id;
            if (DB::table('quantity_logs')->where('client_event_id', $clientEventId)->exists()) {
                continue;
            }

            $qty = is_numeric($rv->value) ? (float) $rv->value : 0.0;
            if ($qty <= 0) {
                $unbackfilledReportValues[] = [
                    'report_value_id' => $rv->rv_id,
                    'field_key'       => $rv->field_key,
                    'value'           => $rv->value,
                    'reason'          => 'non-numeric or non-positive value',
                ];
                continue;
            }

            $sessionItems = DB::table('packing_list_items')
                ->where('shipping_session_id', $rv->shipping_session_id)
                ->where('is_active', true)
                ->get();

            $matchedItem = null;
            if ($sessionItems->count() === 1) {
                $matchedItem = $sessionItems->first();
            } elseif ($sessionItems->count() > 1) {
                $selectedItemName = DB::table('report_values')
                    ->join('template_fields', 'report_values.template_field_id', '=', 'template_fields.id')
                    ->where('report_values.report_id', $rv->report_id)
                    ->where('template_fields.field_key', 'packing_list_item')
                    ->value('report_values.value');

                if ($selectedItemName !== null) {
                    $norm = strtolower(trim((string) $selectedItemName));
                    $matchedItem = $sessionItems->first(
                        fn ($item) => strtolower(trim((string) $item->item_name)) === $norm
                    );
                }
            }

            if (!$matchedItem) {
                $unbackfilledReportValues[] = [
                    'report_value_id' => $rv->rv_id,
                    'report_id'       => $rv->report_id,
                    'field_key'       => $rv->field_key,
                    'reason'          => 'ambiguous or missing matching packing_list_item',
                ];
                continue;
            }

            DB::table('quantity_logs')->insert([
                'id'                    => strtolower((string) Str::ulid()),
                'shipping_session_id'   => $rv->shipping_session_id,
                'session_checkpoint_id' => $rv->session_checkpoint_id,
                'movement_id'           => $rv->movement_id,
                'packing_list_item_id'  => $matchedItem->id,
                'report_id'             => $rv->report_id,
                'action_key'            => $rv->action_key ?? 'operational',
                'quantity'              => $qty,
                'unit'                  => $matchedItem->unit,
                'client_event_id'       => $clientEventId,
                'reported_by'           => $rv->created_by,
                'reported_at'           => $rv->rv_created_at ?? $now,
                'voided_at'             => null,
                'void_reason'           => null,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
        }

        if (!empty($unparseableDocuments) || !empty($unbackfilledReportValues)) {
            Log::info('Packing list & quantity logs backfill completed with skipped items', [
                'unparseable_documents'      => $unparseableDocuments,
                'unbackfilled_report_values' => $unbackfilledReportValues,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('quantity_logs')
            ->where('client_event_id', 'like', 'backfill:%')
            ->delete();

        $referencedItemIds = DB::table('quantity_logs')
            ->distinct()
            ->pluck('packing_list_item_id')
            ->all();

        $deleteQuery = DB::table('packing_list_items');
        if (!empty($referencedItemIds)) {
            $deleteQuery->whereNotIn('id', $referencedItemIds);
        }
        $deleteQuery->delete();

        DB::table('shipping_sessions')->update(['cargo_type' => null]);
    }

    private function inferMeasureType(string $unit, mixed $explicit): string
    {
        if (is_string($explicit) && in_array(strtoupper($explicit), ['COUNT', 'BULK'], true)) {
            return strtoupper($explicit);
        }

        return in_array(strtoupper(trim($unit)), self::BULK_UNITS, true) ? 'BULK' : 'COUNT';
    }
};

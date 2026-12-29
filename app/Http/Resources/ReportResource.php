<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Report Resource
 *
 * Transforms the Report instance model into a consistent JSON structure
 * exposing field values, photos, GPS, and timestamp.
 *
 * @mixin \App\Models\Report
 */
class ReportResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $valuesMap = [];
        $actionsMap = [
            'operational'   => ['values' => [], 'photos' => []],
            'ciqp'          => ['values' => [], 'photos' => []],
            'lashing'       => ['values' => [], 'photos' => []],
            'quantity'      => ['values' => [], 'photos' => []],
            'documentation' => ['values' => [], 'photos' => []],
        ];

        if ($this->relationLoaded('reportValues')) {
            foreach ($this->reportValues as $val) {
                $key = $val->field_key ?? $val->templateField?->field_key ?? (string) $val->template_field_id;
                $valuesMap[$key] = $val->value;
                $actionKey = $val->action_key ?? $val->templateField?->action_key ?? 'operational';
                if (!isset($actionsMap[$actionKey])) {
                    $actionsMap[$actionKey] = ['values' => [], 'photos' => []];
                }
                $actionsMap[$actionKey]['values'][$key] = $val->value;
            }

            // Master identity alias mapping for consistent API consumption
            if (isset($valuesMap['dermaga_pelindo']) && !isset($valuesMap['berth_id'])) {
                $valuesMap['berth_id'] = $valuesMap['dermaga_pelindo'];
            } elseif (isset($valuesMap['berth_id']) && !isset($valuesMap['dermaga_pelindo'])) {
                $valuesMap['dermaga_pelindo'] = $valuesMap['berth_id'];
            }

            if (isset($valuesMap['lokasi_storage']) && !isset($valuesMap['storage_location_id'])) {
                $valuesMap['storage_location_id'] = $valuesMap['lokasi_storage'];
            } elseif (isset($valuesMap['storage_location_id']) && !isset($valuesMap['lokasi_storage'])) {
                $valuesMap['lokasi_storage'] = $valuesMap['storage_location_id'];
            }

            if (isset($valuesMap['driver_name']) && !isset($valuesMap['driver_id'])) {
                $valuesMap['driver_id'] = $valuesMap['driver_name'];
            } elseif (isset($valuesMap['driver_id']) && !isset($valuesMap['driver_name'])) {
                $rawD = $valuesMap['driver_id'];
                $resolvedDriverName = is_numeric($rawD)
                    ? \App\Models\Driver::where('id', (int) $rawD)->value('name')
                    : null;
                $valuesMap['driver_name'] = $resolvedDriverName ?: $rawD;
            }
        }

        if (!isset($valuesMap['delivery_note_date']) && $this->delivery_note_date !== null) {
            $formattedDeliveryNoteDate = $this->delivery_note_date->format('Y-m-d');
            $valuesMap['delivery_note_date'] = $formattedDeliveryNoteDate;
            if (!isset($actionsMap['surat_jalan'])) {
                $actionsMap['surat_jalan'] = ['values' => [], 'photos' => []];
            }
            $actionsMap['surat_jalan']['values']['delivery_note_date'] = $formattedDeliveryNoteDate;
        }

        $photosList = [];
        if ($this->relationLoaded('photos')) {
            foreach ($this->photos as $photo) {
                // Exclude discharge session photos so they never leak into movement/action report photo lists
                if ($photo->discharge_session_id !== null) {
                    continue;
                }
                $fKey = $photo->field_key ?? $photo->templateField?->field_key;
                $aKey = $photo->action_key ?? $photo->templateField?->action_key ?? 'operational';
                $photoItem = [
                    'id'                => (string) $photo->id,
                    'template_field_id' => $photo->template_field_id,
                    'field_key'         => $fKey,
                    'action_key'        => $aKey,
                    'client_event_id'   => $photo->client_event_id,
                    'photo_url'         => $photo->photo_url,
                    'caption'           => $photo->caption,
                    'taken_at'          => $photo->taken_at?->toISOString(),
                ];
                $photosList[] = $photoItem;
                if (!isset($actionsMap[$aKey])) {
                    $actionsMap[$aKey] = ['values' => [], 'photos' => []];
                }
                $actionsMap[$aKey]['photos'][] = $photoItem;
            }
        }

        $picsList = [];
        if ($this->relationLoaded('sessionCheckpoint') && $this->sessionCheckpoint->relationLoaded('pics')) {
            foreach ($this->sessionCheckpoint->pics as $pic) {
                $picsList[] = [
                    'id'                   => (string) $pic->id,
                    'user_id'              => (string) $pic->user_id,
                    'name'                 => $pic->user?->name ?? 'Petugas Lapangan',
                    'responsibility_scope' => $pic->responsibility_scope,
                    'is_primary'           => (bool) $pic->is_primary,
                ];
            }
        }

        $bongkarStatus = null;
        $dischargeSessionsCount = 0;
        if ($this->movement_id !== null) {
            $seq = (int) ($this->sessionCheckpoint?->checkpoint?->sequence ?? 0);
            if (in_array($seq, [1, 2], true)) {
                $bongkarStatus = app(\App\Services\DischargeSessionService::class)
                    ->deriveBongkarStatus($this->resource, $seq);
                $dischargeSessionsCount = \App\Models\DischargeSession::where('report_id', $this->id)
                    ->whereNull('voided_at')
                    ->count();
            }
        }

        $ciqpRecord = null;
        if ($this->movement_id === null && $this->relationLoaded('sessionCheckpoint') && $this->sessionCheckpoint) {
            $ciqpRecord = app(\App\Services\CiqpService::class)->formatSummary($this->sessionCheckpoint);
        }

        return [
            'id'                       => (string) $this->id,
            'session_checkpoint_id'    => (string) $this->session_checkpoint_id,
            'movement_id'              => (string) $this->movement_id,
            'status'                   => $this->status?->value ?? (string) $this->status,
            'action_statuses'          => $this->action_statuses ?? [],
            'version'                  => (int) ($this->version ?? 1),
            'event_at'                 => $this->event_at?->toISOString(),
            'delivery_note_date'       => $this->delivery_note_date?->format('Y-m-d'),
            'moved_quantity'           => $this->moved_quantity !== null ? (float) $this->moved_quantity : null,
            'bongkar_status'           => $bongkarStatus,
            'discharge_sessions_count' => $dischargeSessionsCount,
            'ciqp_record'              => $ciqpRecord,
            'description'           => $this->description,
            'latitude'              => $this->latitude ? (float) $this->latitude : null,
            'longitude'             => $this->longitude ? (float) $this->longitude : null,
            'values'                => $valuesMap,
            'photos'                => $photosList,
            'actions'               => $actionsMap,
            'pics'                  => $picsList,
            'created_at'            => $this->created_at?->toISOString(),
            'updated_at'            => $this->updated_at?->toISOString(),
        ];
    }
}

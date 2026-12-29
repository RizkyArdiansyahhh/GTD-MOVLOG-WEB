<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Movement Resource
 *
 * Transforms the Movement model into a consistent JSON structure for physical transport tracking.
 *
 * @mixin \App\Models\Movement
 */
class MovementResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $targetCheckpointId = (string) ($this->getAttribute('target_checkpoint_id') ?? $this->session_checkpoint_id);
        $isDerivedCheckpoint = $targetCheckpointId !== '' && $targetCheckpointId !== (string) $this->session_checkpoint_id;

        $scopedReportQuery = fn () => $this->reports()->where('session_checkpoint_id', $targetCheckpointId);
        $scopedLogSum = (float) $this->dischargeProgressLogs()
            ->whereHas('report', fn ($q) => $q->where('session_checkpoint_id', $targetCheckpointId))
            ->sum('quantity');
        $scopedMovedVal = $scopedReportQuery()->whereNotNull('moved_quantity')->value('moved_quantity');
        $reportedQty = $scopedLogSum > 0 ? $scopedLogSum : (float) ($scopedMovedVal ?? 0);

        $sessionQty = $this->relationLoaded('sessionCheckpoint')
            ? (float) ($this->sessionCheckpoint?->shippingSession?->total_quantity ?? 0)
            : 0.0;
        $allocated = $this->allocated_quantity !== null ? (float) $this->allocated_quantity : $sessionQty;
        $remainingQty = max(0.0, round($allocated - $reportedQty, 2));
        $percentage = $allocated > 0 ? min(100.0, round(($reportedQty / $allocated) * 100, 2)) : 0.0;

        $rawStatus = $this->status?->value ?? (string) $this->status;
        if ($isDerivedCheckpoint && strtoupper($rawStatus) !== 'CANCELLED') {
            $hasCompletedReport = $scopedReportQuery()
                ->whereRaw('UPPER(status) = ?', ['COMPLETED'])
                ->exists();
            $resolvedStatus = $hasCompletedReport ? 'completed' : 'in_progress';
        } else {
            $resolvedStatus = $rawStatus;
        }

        return [
            'id'                 => (string) $this->id,
            'session_checkpoint_id' => (string) $this->session_checkpoint_id,
            'movement_name'      => $this->movement_name,
            'movement_type'      => $this->movement_type?->value ?? (string) $this->movement_type,
            'parent_movement_id' => $this->parent_movement_id ? (string) $this->parent_movement_id : null,
            'parent_name'        => $this->whenLoaded('parentMovement', fn () => $this->parentMovement?->movement_name),
            'sequence'           => (int) $this->sequence,
            'barge_id'           => $this->barge_id ? (int) $this->barge_id : null,
            'truck_id'           => $this->truck_id ? (int) $this->truck_id : null,
            'allocated_quantity' => $this->allocated_quantity !== null ? (float) $this->allocated_quantity : null,
            'allocated_unit'     => $this->allocated_unit,
            'client_event_id'    => $this->client_event_id,
            'moved_quantity'     => $scopedMovedVal !== null ? (float) $scopedMovedVal : null,
            'reported_quantity'  => $reportedQty,
            'remaining_quantity' => $remainingQty,
            'percentage'         => $percentage,
            'status'             => $resolvedStatus,
            'cancelled_at'       => $this->cancelled_at?->toISOString(),
            'cancelled_by'       => $this->cancelled_by ? (string) $this->cancelled_by : null,
            'cancel_reason'      => $this->cancel_reason,
            'created_at'         => $this->created_at?->toISOString(),
            'updated_at'         => $this->updated_at?->toISOString(),
        ];
    }
}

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
            'moved_quantity'     => $this->reports()->whereNotNull('moved_quantity')->value('moved_quantity') !== null
                ? (float) $this->reports()->whereNotNull('moved_quantity')->value('moved_quantity')
                : null,
            'reported_quantity'  => (function () {
                $logSum = (float) $this->dischargeProgressLogs()->sum('quantity');
                if ($logSum > 0) {
                    return $logSum;
                }
                $reportMoved = (float) ($this->reports()->value('moved_quantity') ?? 0);
                return $reportMoved;
            })(),
            'remaining_quantity' => (function () {
                $sessionQty = $this->relationLoaded('sessionCheckpoint')
                    ? (float) ($this->sessionCheckpoint?->shippingSession?->total_quantity ?? 0)
                    : 0.0;
                $allocated = $this->allocated_quantity !== null ? (float) $this->allocated_quantity : $sessionQty;
                $reported = (float) ($this->dischargeProgressLogs()->sum('quantity') ?: ($this->reports()->value('moved_quantity') ?? 0));
                return max(0.0, round($allocated - $reported, 2));
            })(),
            'percentage'         => (function () {
                $sessionQty = $this->relationLoaded('sessionCheckpoint')
                    ? (float) ($this->sessionCheckpoint?->shippingSession?->total_quantity ?? 0)
                    : 0.0;
                $allocated = $this->allocated_quantity !== null ? (float) $this->allocated_quantity : $sessionQty;
                $reported = (float) ($this->dischargeProgressLogs()->sum('quantity') ?: ($this->reports()->value('moved_quantity') ?? 0));
                if ($allocated <= 0) {
                    return 0.0;
                }
                return min(100.0, round(($reported / $allocated) * 100, 2));
            })(),
            'status'             => $this->status?->value ?? (string) $this->status,
            'cancelled_at'       => $this->cancelled_at?->toISOString(),
            'cancelled_by'       => $this->cancelled_by ? (string) $this->cancelled_by : null,
            'cancel_reason'      => $this->cancel_reason,
            'created_at'         => $this->created_at?->toISOString(),
            'updated_at'         => $this->updated_at?->toISOString(),
        ];
    }
}

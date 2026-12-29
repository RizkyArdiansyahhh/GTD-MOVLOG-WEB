<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\CiqpRecord;
use App\Models\PbmTrip;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PbmTripService
{
    public function listTrips(SessionCheckpoint $checkpoint): Collection
    {
        return PbmTrip::where('session_checkpoint_id', $checkpoint->id)
            ->with([
                'departedByUser:id,name',
                'arrivedByUser:id,name',
                'onboardByUser:id,name',
                'voidedByUser:id,name',
            ])
            ->orderBy('trip_no')
            ->get();
    }

    public function createTrip(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        string $userId,
        ?string $clientEventId = null,
        ?string $notes = null,
    ): PbmTrip {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);
        $this->assertCiqpCleared($checkpoint);

        if ($clientEventId !== null && trim($clientEventId) !== '') {
            $existing = PbmTrip::where('client_event_id', trim($clientEventId))->first();
            if ($existing) {
                return $existing->load(['departedByUser:id,name', 'arrivedByUser:id,name', 'onboardByUser:id,name', 'voidedByUser:id,name']);
            }
        }

        return DB::transaction(function () use ($checkpoint, $userId, $clientEventId, $notes): PbmTrip {
            SessionCheckpoint::where('id', $checkpoint->id)->lockForUpdate()->firstOrFail();

            $hasInProgress = PbmTrip::where('session_checkpoint_id', $checkpoint->id)
                ->where('status', 'in_progress')
                ->exists();
            if ($hasInProgress) {
                throw new BusinessException(
                    'Selesaikan atau batalkan (void) perjalanan PBM yang sedang berjalan sebelum membuat perjalanan baru.',
                    422,
                    'PBM_TRIP_IN_PROGRESS'
                );
            }

            $maxTripNo = (int) PbmTrip::where('session_checkpoint_id', $checkpoint->id)
                ->max('trip_no');

            $trip = PbmTrip::create([
                'session_checkpoint_id' => $checkpoint->id,
                'trip_no'               => $maxTripNo + 1,
                'status'                => 'in_progress',
                'notes'                 => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'client_event_id'       => $clientEventId !== null && trim($clientEventId) !== '' ? trim($clientEventId) : null,
            ]);

            return $trip->load(['departedByUser:id,name', 'arrivedByUser:id,name', 'onboardByUser:id,name', 'voidedByUser:id,name']);
        });
    }

    public function recordMilestone(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        PbmTrip $trip,
        string $milestone,
        string $userId,
        ?float $latitude = null,
        ?float $longitude = null,
        ?Carbon $eventAt = null,
    ): PbmTrip {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);
        $this->assertTripBelongsToCheckpoint($checkpoint, $trip);
        $this->assertCiqpCleared($checkpoint);

        if ($trip->status === 'void') {
            throw new BusinessException('Perjalanan PBM yang sudah dibatalkan (void) tidak dapat diperbarui.', 422, 'PBM_TRIP_VOIDED');
        }

        if (!in_array($milestone, ['departed', 'arrived', 'onboard'], true)) {
            throw new BusinessException("Milestone '{$milestone}' tidak valid. Gunakan departed, arrived, atau onboard.", 422);
        }

        if ($latitude === null || $longitude === null) {
            throw new BusinessException('Koordinat GPS wajib disertakan saat mencatat kejadian perjalanan PBM.', 422, 'GPS_REQUIRED');
        }

        return DB::transaction(function () use ($trip, $milestone, $userId, $latitude, $longitude, $eventAt): PbmTrip {
            $locked = PbmTrip::where('id', $trip->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'void') {
                throw new BusinessException('Perjalanan PBM yang sudah dibatalkan (void) tidak dapat diperbarui.', 422, 'PBM_TRIP_VOIDED');
            }

            $timestamp = $eventAt ?? Carbon::now();
            $updates = match ($milestone) {
                'departed' => [
                    'departed_at'  => $timestamp,
                    'departed_lat' => $latitude,
                    'departed_lng' => $longitude,
                    'departed_by'  => $userId,
                ],
                'arrived' => [
                    'arrived_at'  => $timestamp,
                    'arrived_lat' => $latitude,
                    'arrived_lng' => $longitude,
                    'arrived_by'  => $userId,
                ],
                'onboard' => [
                    'onboard_at'  => $timestamp,
                    'onboard_lat' => $latitude,
                    'onboard_lng' => $longitude,
                    'onboard_by'  => $userId,
                    'status'      => 'completed',
                ],
            };

            $locked->update($updates);

            return $locked->fresh(['departedByUser:id,name', 'arrivedByUser:id,name', 'onboardByUser:id,name', 'voidedByUser:id,name']);
        });
    }

    public function voidTrip(
        ShippingSession $session,
        SessionCheckpoint $checkpoint,
        PbmTrip $trip,
        string $userId,
        string $reason,
    ): PbmTrip {
        $this->assertCheckpointBelongsToSession($session, $checkpoint);
        $this->assertTripBelongsToCheckpoint($checkpoint, $trip);

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new BusinessException('Alasan pembatalan (void) wajib diisi.', 422, 'VOID_REASON_REQUIRED');
        }

        if ($trip->status === 'void') {
            return $trip->load(['departedByUser:id,name', 'arrivedByUser:id,name', 'onboardByUser:id,name', 'voidedByUser:id,name']);
        }

        $trip->update([
            'status'      => 'void',
            'void_reason' => $trimmedReason,
            'voided_by'   => $userId,
            'voided_at'   => Carbon::now(),
        ]);

        return $trip->fresh(['departedByUser:id,name', 'arrivedByUser:id,name', 'onboardByUser:id,name', 'voidedByUser:id,name']);
    }

    private function assertCheckpointBelongsToSession(ShippingSession $session, SessionCheckpoint $checkpoint): void
    {
        if ((string) $checkpoint->shipping_session_id !== (string) $session->id) {
            throw new BusinessException('Tahap checkpoint tidak ditemukan pada sesi pengiriman ini.', 404);
        }
    }

    private function assertTripBelongsToCheckpoint(SessionCheckpoint $checkpoint, PbmTrip $trip): void
    {
        if ((string) $trip->session_checkpoint_id !== (string) $checkpoint->id) {
            throw new BusinessException('Perjalanan PBM tidak ditemukan pada tahap checkpoint ini.', 404);
        }
    }

    private function assertCiqpCleared(SessionCheckpoint $checkpoint): void
    {
        $isCleared = CiqpRecord::where('session_checkpoint_id', $checkpoint->id)
            ->whereRaw("UPPER(status) = 'CLEARED'")
            ->exists();

        if (!$isCleared) {
            throw new BusinessException(
                'Perjalanan PBM belum dapat dicatat sebelum CIQP Clearance berstatus CLEARED.',
                422,
                'CIQP_NOT_CLEARED'
            );
        }
    }
}

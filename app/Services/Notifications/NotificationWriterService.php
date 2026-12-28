<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\NotificationDelivery;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationWriterService
{
    public const DEFAULT_TYPE = 'App\\Notifications\\ShippingSessionNotification';

    /**
     * Single write path for notifications + pending FCM deliveries in one DB transaction.
     * Uses INSERT ... ON CONFLICT (dedupe_key) DO NOTHING so retries are strictly idempotent.
     *
     * @param  array<string, mixed>  $data
     * @return array{notification_id: string, inserted: bool, deliveries_created: int}
     */
    public function writeOnce(
        User $recipient,
        string $eventCode,
        string $shippingSessionId,
        string $dedupeKey,
        array $data,
        string $type = self::DEFAULT_TYPE,
    ): array {
        return DB::transaction(function () use ($recipient, $eventCode, $shippingSessionId, $dedupeKey, $data, $type) {
            $now = now();
            $candidateId = (string) Str::uuid();

            $insertedCount = DB::table('notifications')->insertOrIgnore([
                'id'                  => $candidateId,
                'type'                => $type,
                'event_code'          => $eventCode,
                'shipping_session_id' => $shippingSessionId,
                'dedupe_key'          => $dedupeKey,
                'notifiable_type'     => $recipient->getMorphClass(),
                'notifiable_id'       => (string) $recipient->id,
                'data'                => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'read_at'             => null,
                'created_at'          => $now,
                'updated_at'          => $now,
            ]);

            $notificationId = (string) DB::table('notifications')
                ->where('dedupe_key', $dedupeKey)
                ->value('id');

            // Only create delivery rows if the notification row was actually inserted and user has active push devices
            $deliveriesCreated = 0;
            if ($insertedCount > 0 && $notificationId !== '') {
                $activeDevices = UserDevice::where('user_id', (string) $recipient->id)
                    ->where('is_active', true)
                    ->get(['id']);

                if ($activeDevices->isNotEmpty()) {
                    $rows = $activeDevices->map(fn ($device) => [
                        'id'              => strtolower((string) Str::ulid()),
                        'notification_id' => $notificationId,
                        'user_id'         => (string) $recipient->id,
                        'user_device_id'  => (string) $device->id,
                        'channel'         => 'fcm',
                        'status'          => NotificationDelivery::STATUS_PENDING,
                        'attempts'        => 0,
                        'created_at'      => $now,
                        'updated_at'      => $now,
                    ])->all();

                    $deliveriesCreated = DB::table('notification_deliveries')->insertOrIgnore($rows);
                }
            }

            return [
                'notification_id'    => $notificationId,
                'inserted'           => $insertedCount > 0,
                'deliveries_created' => $deliveriesCreated,
            ];
        });
    }

    /**
     * Mark pending deliveries older than TTL as expired so FCM workers skip stale notifications.
     */
    public function expireStaleDeliveries(?int $ttlSeconds = null): int
    {
        $ttl = $ttlSeconds ?? (int) config('notifications.delivery_ttl_seconds', 86400);
        $cutoff = now()->subSeconds($ttl);

        return NotificationDelivery::where('status', NotificationDelivery::STATUS_PENDING)
            ->where('created_at', '<', $cutoff)
            ->update([
                'status'     => NotificationDelivery::STATUS_EXPIRED,
                'updated_at' => now(),
            ]);
    }

    /**
     * Sweep deliveries stuck in 'processing' longer than $staleMinutes:
     * - If still within TTL: return to 'pending' (at-least-once recovery).
     * - If past TTL: mark as 'failed' with error_message 'stale_processing'.
     *
     * @return array{requeued: int, failed: int}
     */
    public function sweepStaleProcessing(int $staleMinutes = 10, ?int $ttlSeconds = null, bool $dryRun = false): array
    {
        $staleCutoff = now()->subMinutes(max(1, $staleMinutes));
        $ttl = $ttlSeconds ?? (int) config('notifications.delivery_ttl_seconds', 86400);
        $ttlCutoff = now()->subSeconds($ttl);

        $requeueQuery = NotificationDelivery::where('status', NotificationDelivery::STATUS_PROCESSING)
            ->where('updated_at', '<', $staleCutoff)
            ->where('created_at', '>=', $ttlCutoff);

        $failQuery = NotificationDelivery::where('status', NotificationDelivery::STATUS_PROCESSING)
            ->where('updated_at', '<', $staleCutoff)
            ->where('created_at', '<', $ttlCutoff);

        if ($dryRun) {
            return [
                'requeued' => $requeueQuery->count(),
                'failed'   => $failQuery->count(),
            ];
        }

        $now = now();

        $requeued = $requeueQuery->update([
            'status'        => NotificationDelivery::STATUS_PENDING,
            'error_message' => 'requeued_from_stale_processing',
            'updated_at'    => $now,
        ]);

        $failed = $failQuery->update([
            'status'        => NotificationDelivery::STATUS_FAILED,
            'error_message' => 'stale_processing',
            'updated_at'    => $now,
        ]);

        return [
            'requeued' => $requeued,
            'failed'   => $failed,
        ];
    }
}

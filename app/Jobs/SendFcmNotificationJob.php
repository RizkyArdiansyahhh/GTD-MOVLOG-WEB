<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\NotificationDelivery;
use App\Models\UserDevice;
use App\Services\Notifications\Contracts\FcmClientInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendFcmNotificationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public readonly string $deliveryId,
    ) {
        $this->onConnection((string) config('notifications.queue_connection', 'redis_notifications'));
        $this->onQueue((string) config('notifications.queue_name', 'notifications'));
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(FcmClientInterface $fcmClient): void
    {
        // Atomic claim: only one worker can transition pending -> processing
        $claimed = DB::table('notification_deliveries')
            ->where('id', $this->deliveryId)
            ->where('status', NotificationDelivery::STATUS_PENDING)
            ->update([
                'status'     => NotificationDelivery::STATUS_PROCESSING,
                'attempts'   => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $delivery = NotificationDelivery::with('device')->find($this->deliveryId);
        if (!$delivery) {
            return;
        }

        $device = $delivery->device;
        if (!$device || !$device->is_active || empty($device->push_id)) {
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_SKIPPED,
                'error_message' => 'Device missing or inactive',
            ]);
            return;
        }

        if ($device->push_id_type !== 'fcm_token') {
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_SKIPPED,
                'error_message' => "Unsupported push_id_type '{$device->push_id_type}' for FCM registration token delivery",
            ]);
            return;
        }

        $ttlSeconds = (int) config('notifications.delivery_ttl_seconds', 86400);
        if ($delivery->created_at && $delivery->created_at->lt(now()->subSeconds($ttlSeconds))) {
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_EXPIRED,
                'error_message' => 'Delivery exceeded TTL',
            ]);
            return;
        }

        if (!config('notifications.fcm_enabled', false)) {
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_SKIPPED,
                'error_message' => 'FCM disabled',
            ]);
            return;
        }

        $notificationRow = DB::table('notifications')->where('id', $delivery->notification_id)->first();
        if (!$notificationRow) {
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_SKIPPED,
                'error_message' => 'Notification record not found',
            ]);
            return;
        }

        $payloadData = json_decode((string) ($notificationRow->data ?? '{}'), true);
        if (!is_array($payloadData)) {
            $payloadData = [];
        }

        $eventCode = (string) ($notificationRow->event_code ?? ($payloadData['event_code'] ?? ''));
        $assignmentNo = (string) ($payloadData['assignment_no'] ?? '');

        // Lock-screen safe short title & body (avoid sensitive cargo/customer details)
        [$title, $body] = $this->buildLockScreenCopy($eventCode, $assignmentNo, $payloadData);

        $shippingSessionId = (string) ($notificationRow->shipping_session_id ?? ($payloadData['shipping_session_id'] ?? ($payloadData['shipment_id'] ?? '')));

        // Strictly string values for FCM data payload
        $fcmData = [
            'notification_id'       => (string) $delivery->notification_id,
            'event_code'            => $eventCode,
            'shipping_session_id'   => $shippingSessionId,
            'session_checkpoint_id' => (string) ($payloadData['session_checkpoint_id'] ?? ''),
            'checkpoint_sequence'   => isset($payloadData['checkpoint_sequence']) && $payloadData['checkpoint_sequence'] !== null
                ? (string) $payloadData['checkpoint_sequence']
                : '',
            'assignment_no'         => $assignmentNo,
        ];

        $collapseTag = ($eventCode !== '' && $shippingSessionId !== '')
            ? strtolower("{$eventCode}:{$shippingSessionId}")
            : (string) $delivery->notification_id;
        $collapseKey = ($eventCode !== '' && $shippingSessionId !== '')
            ? strtolower("{$eventCode}_{$shippingSessionId}")
            : null;

        $androidOptions = [
            'channel_id'   => (string) config('notifications.android_channel_id', 'gtd_shipping_updates'),
            'priority'     => 'high',
            'tag'          => $collapseTag,
            'collapse_key' => $collapseKey,
        ];

        try {
            $result = $fcmClient->send(
                token: (string) $device->push_id,
                title: $title,
                body: $body,
                data: $fcmData,
                androidOptions: $androidOptions,
            );

            if ($result->sent) {
                $delivery->update([
                    'status'              => NotificationDelivery::STATUS_SENT,
                    'provider_message_id' => $result->providerMessageId,
                    'error_message'       => null,
                    'sent_at'             => now(),
                ]);
                return;
            }

            if ($result->permanentFailure) {
                $delivery->update([
                    'status'        => NotificationDelivery::STATUS_FAILED,
                    'error_message' => $result->errorMessage ?? 'Permanent FCM failure',
                ]);

                if ($result->deactivateDevice) {
                    UserDevice::where('id', $device->id)->update(['is_active' => false]);
                } else {
                    Log::error('FCM permanent non-token failure; device kept active.', [
                        'delivery_id'     => (string) $delivery->id,
                        'notification_id' => (string) $delivery->notification_id,
                        'user_device_id'  => (string) $device->id,
                        'error_code'      => $result->errorCode,
                        'error_message'   => $result->errorMessage,
                    ]);
                }
                return;
            }
        } catch (\Throwable $e) {
            Log::error('FCM transient delivery error; requeuing for retry/backoff.', [
                'delivery_id'     => (string) $delivery->id,
                'notification_id' => (string) $delivery->notification_id,
                'user_device_id'  => (string) $device->id,
                'error'           => $e->getMessage(),
            ]);

            // Return to pending so the next retry attempt can atomically re-claim it
            $delivery->update([
                'status'        => NotificationDelivery::STATUS_PENDING,
                'error_message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        NotificationDelivery::where('id', $this->deliveryId)
            ->whereIn('status', [NotificationDelivery::STATUS_PENDING, NotificationDelivery::STATUS_PROCESSING])
            ->update([
                'status'        => NotificationDelivery::STATUS_FAILED,
                'error_message' => $exception->getMessage(),
                'updated_at'    => now(),
            ]);
    }

    /**
     * @param  array<string, mixed>  $payloadData
     * @return array{0: string, 1: string}
     */
    private function buildLockScreenCopy(string $eventCode, string $assignmentNo, array $payloadData = []): array
    {
        $ref = $assignmentNo !== '' ? $assignmentNo : 'pengiriman';
        $stageName = is_string($payloadData['stage_name'] ?? null)
            ? trim($payloadData['stage_name'])
            : '';
        $stageCount = isset($payloadData['stage_count']) ? (int) $payloadData['stage_count'] : 0;
        $isNextPic = ($payloadData['is_next_pic'] ?? false) === true;

        return match ($eventCode) {
            'SESSION_CREATED' => [
                'Sesi Pengiriman Baru',
                "Sesi {$ref} telah dibuat.",
            ],
            'SESSION_ASSIGNED' => $stageName !== ''
                ? ['Penugasan Baru', "Tahap {$stageName} · {$ref}"]
                : ($stageCount > 1
                    ? ['Penugasan Sesi Baru', "{$stageCount} tahap ditugaskan · {$ref}"]
                    : ['Penugasan Baru', "Anda ditugaskan pada {$ref}."]),
            'SESSION_UNASSIGNED' => [
                __('notifications.push.session_unassigned_title', [], 'id'),
                is_string($payloadData['title'] ?? null) && trim($payloadData['title']) !== ''
                    ? trim($payloadData['title'])
                    : __('notifications.internal.session_unassigned', ['assignment_no' => $ref], 'id'),
            ],
            'SESSION_UPDATED' => $isNextPic && $stageName !== ''
                ? ["Tahap {$stageName} Siap", "Giliran Anda pada {$ref}."]
                : ($stageName !== ''
                    ? ['Pembaruan Tahap', "{$ref} berlanjut ke {$stageName}."]
                    : ['Pembaruan Tahap', "{$ref} berlanjut ke tahap berikutnya."]),
            'SESSION_COMPLETED' => [
                'Pengiriman Selesai',
                "{$ref} telah selesai di tujuan.",
            ],
            default => [
                'Notifikasi GTD',
                "Ada pembaruan pada {$ref}.",
            ],
        };
    }
}

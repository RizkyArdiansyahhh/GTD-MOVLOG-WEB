<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCompleted;
use App\Events\ShippingSession\SessionCreated;
use App\Events\ShippingSession\SessionUpdated;
use App\Services\Notifications\NotificationWriterService;
use App\Services\Notifications\SessionNotificationRecipientResolver;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;

class DispatchSessionNotifications implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;

    public string $connection = 'redis_notifications';
    public string $queue = 'notifications';

    public function __construct(
        private readonly SessionNotificationRecipientResolver $resolver,
        private readonly NotificationWriterService $writer,
    ) {
        $this->connection = (string) config('notifications.queue_connection', 'redis_notifications');
        $this->queue = (string) config('notifications.queue_name', 'notifications');
    }

    public function viaConnection(): string
    {
        return (string) config('notifications.queue_connection', 'redis_notifications');
    }

    public function viaQueue(): string
    {
        return (string) config('notifications.queue_name', 'notifications');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(SessionCreated|SessionAssigned|SessionUpdated|SessionCompleted $event): void
    {
        if ($event->pipelineMode !== 'new') {
            return;
        }

        match (true) {
            $event instanceof SessionCreated   => $this->handleCreated($event),
            $event instanceof SessionAssigned  => $this->handleAssigned($event),
            $event instanceof SessionUpdated   => $this->handleUpdated($event),
            $event instanceof SessionCompleted => $this->handleCompleted($event),
        };
    }

    private function handleCreated(SessionCreated $event): void
    {
        $session = $event->session;
        $recipients = $this->resolver->forSessionCreated($session, $event->actorId);

        foreach ($recipients as $user) {
            $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_CREATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_CREATED:{$session->id}:init:{$user->id}",
                data: [
                    'type'          => 'session_created',
                    'event_code'    => 'SESSION_CREATED',
                    'title'         => __('notifications.internal.session_created', ['assignment_no' => $session->assignment_no], 'id'),
                    'shipment_id'   => (string) $session->id,
                    'assignment_no' => (string) $session->assignment_no,
                    'url'           => "/sesi-pekerja/{$session->id}",
                ],
            );
        }
    }

    private function handleAssigned(SessionAssigned $event): void
    {
        $session = $event->session;
        $recipients = $this->resolver->forSessionAssigned($event->addedPicUserIds, $event->actorId);

        foreach ($recipients as $user) {
            $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_ASSIGNED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_ASSIGNED:{$session->id}:{$event->batchUlid}:{$user->id}",
                data: [
                    'type'          => 'session_assigned',
                    'event_code'    => 'SESSION_ASSIGNED',
                    'title'         => __('notifications.internal.session_assigned', ['assignment_no' => $session->assignment_no], 'id'),
                    'shipment_id'   => (string) $session->id,
                    'assignment_no' => (string) $session->assignment_no,
                    'url'           => "/sesi-pekerja/{$session->id}",
                ],
            );
        }
    }

    private function handleUpdated(SessionUpdated $event): void
    {
        $session = $event->session;
        $completedCp = $event->completedCheckpoint;
        $completedCp->loadMissing('checkpoint');
        $event->nextCheckpoint?->loadMissing('checkpoint');

        $seq = (int) ($completedCp->checkpoint?->sequence ?? 0);
        $checkpointNameEn = $completedCp->checkpoint?->name ?? __('notifications.fallback.transit_checkpoint', [], 'en');
        $nextStageName = $event->nextCheckpoint?->checkpoint?->name;
        $internalNextName = $nextStageName ?? __('notifications.fallback.next_stage', [], 'id');

        $groups = $this->resolver->forSessionUpdated($session, $event->nextCheckpoint, $event->actorId);

        $monitoringUrl = '/monitoring-checkpoint/' . rawurlencode((string) $session->assignment_no);

        foreach ($groups['internal'] as $user) {
            $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UPDATED:{$session->id}:stage_{$seq}:{$user->id}",
                data: [
                    'type'          => 'session_updated',
                    'event_code'    => 'SESSION_UPDATED',
                    'title'         => __('notifications.internal.session_updated', [
                        'assignment_no' => $session->assignment_no,
                        'next_stage'    => $internalNextName,
                    ], 'id'),
                    'shipment_id'   => (string) $session->id,
                    'assignment_no' => (string) $session->assignment_no,
                    'url'           => $monitoringUrl,
                ],
            );
        }

        // Customer: single combined English message matching legacy ShipmentStageUpdated language
        $customerTitle = $nextStageName
            ? __('notifications.customer.session_updated_with_next', [
                'assignment_no'        => $session->assignment_no,
                'checkpoint_name'      => $checkpointNameEn,
                'next_checkpoint_name' => $nextStageName,
            ], 'en')
            : __('notifications.customer.session_updated_only', [
                'assignment_no'   => $session->assignment_no,
                'checkpoint_name' => $checkpointNameEn,
            ], 'en');

        foreach ($groups['customer'] as $customerUser) {
            $this->writer->writeOnce(
                recipient: $customerUser,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UPDATED:{$session->id}:stage_{$seq}:{$customerUser->id}",
                data: [
                    'type'                 => 'shipment_stage_updated',
                    'event_code'           => 'SESSION_UPDATED',
                    'title'                => $customerTitle,
                    'shipment_id'          => (string) $session->id,
                    'assignment_no'        => (string) $session->assignment_no,
                    'checkpoint_name'      => (string) $checkpointNameEn,
                    'next_checkpoint_name' => $nextStageName !== null ? (string) $nextStageName : null,
                    'checkpoint_status'    => 'COMPLETED',
                    'url'                  => "/customer/monitoring-barang/{$session->id}",
                ],
            );
        }
    }

    private function handleCompleted(SessionCompleted $event): void
    {
        $session = $event->session;
        $destinationEn = $session->destination ?: __('notifications.fallback.destination', [], 'en');
        $destinationId = $session->destination ?: __('notifications.fallback.destination', [], 'id');
        $groups = $this->resolver->forSessionCompleted($session, $event->actorId);

        $monitoringUrl = '/monitoring-checkpoint/' . rawurlencode((string) $session->assignment_no);

        foreach ($groups['internal'] as $user) {
            $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_COMPLETED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_COMPLETED:{$session->id}:delivered:{$user->id}",
                data: [
                    'type'          => 'session_completed',
                    'event_code'    => 'SESSION_COMPLETED',
                    'title'         => __('notifications.internal.session_completed', [
                        'assignment_no' => $session->assignment_no,
                        'destination'   => $destinationId,
                    ], 'id'),
                    'shipment_id'   => (string) $session->id,
                    'assignment_no' => (string) $session->assignment_no,
                    'destination'   => (string) $destinationId,
                    'url'           => $monitoringUrl,
                ],
            );
        }

        // Customer parity with legacy ShipmentCompleted
        foreach ($groups['customer'] as $customerUser) {
            $this->writer->writeOnce(
                recipient: $customerUser,
                eventCode: 'SESSION_COMPLETED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_COMPLETED:{$session->id}:delivered:{$customerUser->id}",
                data: [
                    'type'          => 'shipment_completed',
                    'event_code'    => 'SESSION_COMPLETED',
                    'title'         => __('notifications.customer.session_completed', [
                        'assignment_no' => $session->assignment_no,
                        'destination'   => $destinationEn,
                    ], 'en'),
                    'shipment_id'   => (string) $session->id,
                    'assignment_no' => (string) $session->assignment_no,
                    'destination'   => (string) $destinationEn,
                    'url'           => "/customer/monitoring-barang/{$session->id}",
                ],
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCompleted;
use App\Events\ShippingSession\SessionCreated;
use App\Events\ShippingSession\SessionUpdated;
use App\Jobs\SendFcmNotificationJob;
use App\Models\NotificationDelivery;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\User;
use App\Services\Notifications\NotificationRealtimeBroadcaster;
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
        private readonly NotificationRealtimeBroadcaster $realtimeBroadcaster,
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

        /** @var list<array{user: User, notification_id: string, pipeline_mode: string}> $pendingRealtime */
        $pendingRealtime = [];

        match (true) {
            $event instanceof SessionCreated   => $this->handleCreated($event, $pendingRealtime),
            $event instanceof SessionAssigned  => $this->handleAssigned($event, $pendingRealtime),
            $event instanceof SessionUpdated   => $this->handleUpdated($event, $pendingRealtime),
            $event instanceof SessionCompleted => $this->handleCompleted($event, $pendingRealtime),
        };

        $this->flushRealtimeBroadcasts($pendingRealtime);
    }

    /**
     * @param  list<array{user: User, notification_id: string, pipeline_mode: string}>  $pendingRealtime
     */
    private function handleCreated(SessionCreated $event, array &$pendingRealtime): void
    {
        $session = $event->session;
        $recipients = $this->resolver->forSessionCreated($session, $event->actorId);

        foreach ($recipients as $user) {
            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_CREATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_CREATED:{$session->id}:init:{$user->id}",
                data: [
                    'type'                  => 'session_created',
                    'event_code'            => 'SESSION_CREATED',
                    'title'                 => __('notifications.internal.session_created', ['assignment_no' => $session->assignment_no], 'id'),
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => null,
                    'checkpoint_sequence'   => null,
                    'assignment_no'         => (string) $session->assignment_no,
                    'url'                   => "/sesi-pekerja/{$session->id}",
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
        }
    }

    /**
     * @param  list<array{user: User, notification_id: string, pipeline_mode: string}>  $pendingRealtime
     */
    private function handleAssigned(SessionAssigned $event, array &$pendingRealtime): void
    {
        $session = $event->session;
        $addedRecipients = $this->resolver->forSessionAssigned(
            $event->addedPicUserIds,
            $event->actorId,
            $event->addedStagesByUser,
            $event->removedStagesByUser,
        );
        $removedRecipients = $this->resolver->forSessionUnassigned(
            $event->removedPicUserIds,
            $event->addedPicUserIds,
            $event->actorId,
            $event->removedStagesByUser,
            $event->addedStagesByUser,
        );

        if ($addedRecipients->isEmpty() && $removedRecipients->isEmpty()) {
            return;
        }

        $sessionCheckpoints = SessionCheckpoint::query()
            ->with('checkpoint')
            ->where('shipping_session_id', $session->id)
            ->get()
            ->sortBy(fn (SessionCheckpoint $cp) => (int) ($cp->checkpoint?->sequence ?? 999))
            ->values();

        $pivotByCheckpoint = SessionCheckpointPic::query()
            ->whereIn('session_checkpoint_id', $sessionCheckpoints->pluck('id'))
            ->get()
            ->groupBy('session_checkpoint_id');

        $stagesHeldByUser = static function (string $userId) use ($sessionCheckpoints, $pivotByCheckpoint) {
            return $sessionCheckpoints->filter(function (SessionCheckpoint $cp) use ($userId, $pivotByCheckpoint): bool {
                if ((string) ($cp->pic_user_id ?? '') === $userId) {
                    return true;
                }
                $pics = $pivotByCheckpoint->get($cp->id);
                return $pics !== null && $pics->contains(fn (SessionCheckpointPic $p) => (string) $p->user_id === $userId);
            })->values();
        };

        foreach ($addedRecipients as $user) {
            $userId = (string) $user->id;
            $assignedStages = $stagesHeldByUser($userId);

            $checkpointId = null;
            $checkpointSeq = null;
            $stageName = null;
            $stageCount = $assignedStages->count();
            $stageSummary = null;

            if ($stageCount === 1) {
                /** @var SessionCheckpoint $single */
                $single = $assignedStages->first();
                $checkpointId = (string) $single->id;
                $checkpointSeq = $single->checkpoint?->sequence !== null
                    ? (int) $single->checkpoint->sequence
                    : null;
                $stageName = (string) ($single->checkpoint?->name ?? __('notifications.fallback.transit_checkpoint', [], 'id'));
                $title = __('notifications.internal.session_assigned_single_stage', [
                    'sequence'      => $checkpointSeq ?? 1,
                    'stage_name'    => $stageName,
                    'assignment_no' => $session->assignment_no,
                ], 'id');
            } elseif ($stageCount > 1) {
                $sequences = $assignedStages
                    ->map(fn (SessionCheckpoint $cp) => (int) ($cp->checkpoint?->sequence ?? 0))
                    ->filter(fn (int $s) => $s > 0)
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();
                $stageSummary = $this->formatStageSummary($sequences, $stageCount);
                $title = __('notifications.internal.session_assigned_multi_stage', [
                    'count'         => $stageCount,
                    'stage_summary' => $stageSummary,
                    'assignment_no' => $session->assignment_no,
                ], 'id');
            } else {
                $title = __('notifications.internal.session_assigned', [
                    'assignment_no' => $session->assignment_no,
                ], 'id');
            }

            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_ASSIGNED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_ASSIGNED:{$session->id}:{$event->batchUlid}:{$user->id}",
                data: [
                    'type'                  => 'session_assigned',
                    'event_code'            => 'SESSION_ASSIGNED',
                    'title'                 => $title,
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $checkpointId,
                    'checkpoint_sequence'   => $checkpointSeq,
                    'stage_name'            => $stageName,
                    'stage_count'           => $stageCount > 0 ? $stageCount : null,
                    'stage_summary'         => $stageSummary,
                    'assignment_no'         => (string) $session->assignment_no,
                    'url'                   => "/sesi-pekerja/{$session->id}",
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
        }

        foreach ($removedRecipients as $user) {
            $userId = (string) $user->id;
            $remainingStages = $stagesHeldByUser($userId);

            $removedStageName = null;
            $removedStageCount = null;
            $removedStageSummary = null;

            if ($remainingStages->isEmpty()) {
                $title = __('notifications.internal.session_unassigned', [
                    'assignment_no' => $session->assignment_no,
                ], 'id');
            } else {
                $addedStageIdsForUser = array_values(array_unique(array_filter(array_map(
                    'strval',
                    (array) ($event->addedStagesByUser[$userId] ?? [])
                ))));
                $removedStageIds = array_values(array_diff(
                    array_values(array_unique(array_filter(array_map(
                        'strval',
                        (array) ($event->removedStagesByUser[$userId] ?? [])
                    )))),
                    $addedStageIdsForUser,
                ));
                $removedStages = $sessionCheckpoints
                    ->filter(fn (SessionCheckpoint $cp) => in_array((string) $cp->id, $removedStageIds, true))
                    ->values();
                $removedStageCount = $removedStages->count();

                if ($removedStageCount === 1) {
                    /** @var SessionCheckpoint $singleRemoved */
                    $singleRemoved = $removedStages->first();
                    $removedSeq = $singleRemoved->checkpoint?->sequence !== null
                        ? (int) $singleRemoved->checkpoint->sequence
                        : 1;
                    $removedStageName = (string) ($singleRemoved->checkpoint?->name ?? __('notifications.fallback.transit_checkpoint', [], 'id'));
                    $title = __('notifications.internal.session_unassigned_single_stage', [
                        'sequence'      => $removedSeq,
                        'stage_name'    => $removedStageName,
                        'assignment_no' => $session->assignment_no,
                    ], 'id');
                } elseif ($removedStageCount > 1) {
                    $sequences = $removedStages
                        ->map(fn (SessionCheckpoint $cp) => (int) ($cp->checkpoint?->sequence ?? 0))
                        ->filter(fn (int $s) => $s > 0)
                        ->unique()
                        ->sort()
                        ->values()
                        ->all();
                    $removedStageSummary = $this->formatStageSummary($sequences, $removedStageCount);
                    $title = __('notifications.internal.session_unassigned_multi_stage', [
                        'count'         => $removedStageCount,
                        'stage_summary' => $removedStageSummary,
                        'assignment_no' => $session->assignment_no,
                    ], 'id');
                } else {
                    $removedStageCount = null;
                    $title = __('notifications.internal.session_unassigned_stage_fallback', [
                        'assignment_no' => $session->assignment_no,
                    ], 'id');
                }
            }

            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_UNASSIGNED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UNASSIGNED:{$session->id}:{$event->batchUlid}:{$user->id}",
                data: [
                    'type'                  => 'session_unassigned',
                    'event_code'            => 'SESSION_UNASSIGNED',
                    'title'                 => $title,
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => null,
                    'checkpoint_sequence'   => null,
                    'stage_name'            => $removedStageName,
                    'stage_count'           => $removedStageCount,
                    'stage_summary'         => $removedStageSummary,
                    'assignment_no'         => (string) $session->assignment_no,
                    'url'                   => null,
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
        }
    }

    /**
     * @param  list<int>  $sequences
     */
    private function formatStageSummary(array $sequences, int $count): string
    {
        if (empty($sequences)) {
            return "{$count} tahap";
        }
        $min = $sequences[0];
        $max = $sequences[count($sequences) - 1];
        if (count($sequences) >= 3 && ($max - $min + 1) === count($sequences)) {
            return "Tahap {$min}–{$max}";
        }

        return 'Tahap ' . implode(', ', $sequences);
    }

    /**
     * @param  list<array{user: User, notification_id: string, pipeline_mode: string}>  $pendingRealtime
     */
    private function handleUpdated(SessionUpdated $event, array &$pendingRealtime): void
    {
        $session = $event->session;
        $completedCp = $event->completedCheckpoint;
        $completedCp->loadMissing('checkpoint');
        $event->nextCheckpoint?->loadMissing('checkpoint');

        $seq = (int) ($completedCp->checkpoint?->sequence ?? 0);
        $checkpointNameEn = $completedCp->checkpoint?->name ?? __('notifications.fallback.transit_checkpoint', [], 'en');
        $completedStageNameId = $completedCp->checkpoint?->name ?? __('notifications.fallback.transit_checkpoint', [], 'id');
        $nextStageName = $event->nextCheckpoint?->checkpoint?->name;
        $internalNextName = $nextStageName ?? __('notifications.fallback.next_stage', [], 'id');

        $groups = $this->resolver->forSessionUpdated($session, $event->nextCheckpoint, $event->actorId);

        $monitoringUrl = '/monitoring-checkpoint/' . rawurlencode((string) $session->assignment_no);
        $nextCheckpointId = $event->nextCheckpoint ? (string) $event->nextCheckpoint->id : null;
        $nextCheckpointSeq = $event->nextCheckpoint?->checkpoint?->sequence !== null
            ? (int) $event->nextCheckpoint->checkpoint->sequence
            : null;

        $nextPicTitle = __('notifications.internal.session_updated_pic', [
            'next_stage'    => $internalNextName,
            'assignment_no' => $session->assignment_no,
        ], 'id');

        foreach ($groups['next_pic'] as $user) {
            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UPDATED:{$session->id}:stage_{$seq}:{$user->id}",
                data: [
                    'type'                  => 'session_updated',
                    'event_code'            => 'SESSION_UPDATED',
                    'title'                 => $nextPicTitle,
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $nextCheckpointId,
                    'checkpoint_sequence'   => $nextCheckpointSeq,
                    'stage_name'            => $nextStageName !== null ? (string) $nextStageName : null,
                    'is_next_pic'           => true,
                    'recipient_role'        => 'next_pic',
                    'assignment_no'         => (string) $session->assignment_no,
                    'url'                   => $monitoringUrl,
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
        }

        $monitorTitle = __('notifications.internal.session_updated', [
            'completed_stage' => $completedStageNameId,
            'assignment_no'   => $session->assignment_no,
            'next_stage'      => $internalNextName,
        ], 'id');

        foreach ($groups['monitor'] as $user) {
            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UPDATED:{$session->id}:stage_{$seq}:{$user->id}",
                data: [
                    'type'                  => 'session_updated',
                    'event_code'            => 'SESSION_UPDATED',
                    'title'                 => $monitorTitle,
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $nextCheckpointId,
                    'checkpoint_sequence'   => $nextCheckpointSeq,
                    'stage_name'            => $nextStageName !== null ? (string) $nextStageName : null,
                    'is_next_pic'           => false,
                    'recipient_role'        => 'monitor',
                    'assignment_no'         => (string) $session->assignment_no,
                    'url'                   => $monitoringUrl,
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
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
            $result = $this->writer->writeOnce(
                recipient: $customerUser,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_UPDATED:{$session->id}:stage_{$seq}:{$customerUser->id}",
                data: [
                    'type'                  => 'shipment_stage_updated',
                    'event_code'            => 'SESSION_UPDATED',
                    'title'                 => $customerTitle,
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $nextCheckpointId,
                    'checkpoint_sequence'   => $nextCheckpointSeq,
                    'assignment_no'         => (string) $session->assignment_no,
                    'checkpoint_name'       => (string) $checkpointNameEn,
                    'next_checkpoint_name'  => $nextStageName !== null ? (string) $nextStageName : null,
                    'checkpoint_status'     => 'COMPLETED',
                    'url'                   => "/customer/monitoring-barang/{$session->id}",
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);
        }
    }

    /**
     * @param  list<array{user: User, notification_id: string, pipeline_mode: string}>  $pendingRealtime
     */
    private function handleCompleted(SessionCompleted $event, array &$pendingRealtime): void
    {
        $session = $event->session;
        $event->completedCheckpoint->loadMissing('checkpoint');
        $completedCheckpointId = (string) $event->completedCheckpoint->id;
        $completedCheckpointSeq = $event->completedCheckpoint->checkpoint?->sequence !== null
            ? (int) $event->completedCheckpoint->checkpoint->sequence
            : null;
        $destinationEn = $session->destination ?: __('notifications.fallback.destination', [], 'en');
        $destinationId = $session->destination ?: __('notifications.fallback.destination', [], 'id');
        $groups = $this->resolver->forSessionCompleted($session, $event->actorId);

        $monitoringUrl = '/monitoring-checkpoint/' . rawurlencode((string) $session->assignment_no);

        foreach ($groups['internal'] as $user) {
            $result = $this->writer->writeOnce(
                recipient: $user,
                eventCode: 'SESSION_COMPLETED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_COMPLETED:{$session->id}:delivered:{$user->id}",
                data: [
                    'type'                  => 'session_completed',
                    'event_code'            => 'SESSION_COMPLETED',
                    'title'                 => __('notifications.internal.session_completed', [
                        'assignment_no' => $session->assignment_no,
                        'destination'   => $destinationId,
                    ], 'id'),
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $completedCheckpointId,
                    'checkpoint_sequence'   => $completedCheckpointSeq,
                    'assignment_no'         => (string) $session->assignment_no,
                    'destination'           => (string) $destinationId,
                    'url'                   => $monitoringUrl,
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);

            if ($result['inserted']) {
                $pendingRealtime[] = [
                    'user'            => $user,
                    'notification_id' => $result['notification_id'],
                    'pipeline_mode'   => $event->pipelineMode,
                ];
            }
        }

        // Customer parity with legacy ShipmentCompleted
        foreach ($groups['customer'] as $customerUser) {
            $result = $this->writer->writeOnce(
                recipient: $customerUser,
                eventCode: 'SESSION_COMPLETED',
                shippingSessionId: (string) $session->id,
                dedupeKey: "SESSION_COMPLETED:{$session->id}:delivered:{$customerUser->id}",
                data: [
                    'type'                  => 'shipment_completed',
                    'event_code'            => 'SESSION_COMPLETED',
                    'title'                 => __('notifications.customer.session_completed', [
                        'assignment_no' => $session->assignment_no,
                        'destination'   => $destinationEn,
                    ], 'en'),
                    'shipment_id'           => (string) $session->id,
                    'shipping_session_id'   => (string) $session->id,
                    'session_checkpoint_id' => $completedCheckpointId,
                    'checkpoint_sequence'   => $completedCheckpointSeq,
                    'assignment_no'         => (string) $session->assignment_no,
                    'destination'           => (string) $destinationEn,
                    'url'                   => "/customer/monitoring-barang/{$session->id}",
                ],
            );

            $this->dispatchPendingFcmDeliveries($result['notification_id']);
        }
    }

    /**
     * Flush realtime broadcasts AFTER all notification writes and pending FCM jobs have been
     * dispatched. Stops after the first failure within a single listener execution so Reverb
     * downtime only incurs one attempt and one exception report per execution.
     *
     * @param  list<array{user: User, notification_id: string, pipeline_mode: string}>  $pendingRealtime
     */
    private function flushRealtimeBroadcasts(array $pendingRealtime): void
    {
        foreach ($pendingRealtime as $item) {
            try {
                $succeeded = $this->realtimeBroadcaster->broadcastCreated(
                    $item['user'],
                    $item['notification_id'],
                    $item['pipeline_mode'],
                );
            } catch (\Throwable $e) {
                report($e);
                break;
            }

            if ($succeeded === false) {
                break;
            }
        }
    }

    /**
     * Dispatch FCM jobs for ALL pending deliveries of this notification_id (including retries
     * where the notification row was already inserted before a previous listener crash).
     */
    private function dispatchPendingFcmDeliveries(string $notificationId): void
    {
        if ($notificationId === '') {
            return;
        }

        $pendingIds = NotificationDelivery::where('notification_id', $notificationId)
            ->where('channel', 'fcm')
            ->where('status', NotificationDelivery::STATUS_PENDING)
            ->pluck('id');

        foreach ($pendingIds as $deliveryId) {
            SendFcmNotificationJob::dispatch((string) $deliveryId);
        }
    }
}

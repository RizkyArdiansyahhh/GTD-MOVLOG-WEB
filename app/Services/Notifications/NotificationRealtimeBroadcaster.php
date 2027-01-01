<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Events\Notifications\UserNotificationCreated;
use App\Events\Notifications\UserNotificationsRead;
use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;

class NotificationRealtimeBroadcaster
{
    public function __construct(
        private readonly NotificationInboxService $inboxService,
    ) {}

    public function isEnabled(?string $pipelineMode = null): bool
    {
        if (! (bool) config('notifications.realtime_enabled', false)) {
            return false;
        }

        $effectivePipeline = $pipelineMode ?? (string) config('notifications.pipeline', 'legacy');

        return $effectivePipeline === 'new';
    }

    /**
     * Broadcast a newly inserted notification to the recipient's private channel.
     * Returns false when broadcasting failed (after reporting the exception once),
     * or true when broadcast succeeded or was intentionally skipped.
     */
    public function broadcastCreated(
        User $recipient,
        string $notificationId,
        string $pipelineMode = 'new',
    ): bool {
        if ($notificationId === '' || ! $this->isEnabled($pipelineMode)) {
            return true;
        }

        try {
            /** @var DatabaseNotification|null $notification */
            $notification = $recipient->notifications()
                ->where('id', $notificationId)
                ->first();

            if (! $notification) {
                return true;
            }

            $payload = $this->inboxService->formatForWeb($notification);
            $unreadCount = $this->inboxService->unreadCount($recipient);

            broadcast(new UserNotificationCreated(
                recipientUserId: (string) $recipient->id,
                notification: $payload,
                unreadCount: $unreadCount,
            ));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * @param  list<string>  $ids
     */
    public function broadcastRead(
        User $user,
        bool $all,
        array $ids,
        int $unreadCount,
        ?string $readAt = null,
    ): void {
        if (! $this->isEnabled()) {
            return;
        }

        try {
            broadcast(new UserNotificationsRead(
                userId: (string) $user->id,
                all: $all,
                ids: array_values(array_map('strval', $ids)),
                readAt: $readAt ?? now()->toISOString(),
                unreadCount: $unreadCount,
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

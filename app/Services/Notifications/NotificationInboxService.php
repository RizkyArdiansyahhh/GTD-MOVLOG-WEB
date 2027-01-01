<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\User;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;

class NotificationInboxService
{
    /**
     * Format a DatabaseNotification for existing Web Internal inbox (exact legacy shape).
     *
     * @return array<string, mixed>
     */
    public function formatForWeb(DatabaseNotification $n, string $defaultUrl = '/monitoring-checkpoint'): array
    {
        $data = is_array($n->data) ? $n->data : [];

        return [
            'id'               => (string) $n->id,
            'type'             => $data['type'] ?? 'general',
            'title'            => $data['title'] ?? 'Notifikasi',
            'assignment_no'    => $data['assignment_no'] ?? null,
            'url'              => array_key_exists('url', $data) ? $data['url'] : $defaultUrl,
            'read_at'          => $n->read_at?->toISOString(),
            'created_at'       => $n->created_at?->toISOString(),
            'created_at_human' => $n->created_at?->diffForHumans(),
        ];
    }

    /**
     * Format a DatabaseNotification for Mobile API (superset of web shape with deep-link metadata).
     *
     * @return array<string, mixed>
     */
    public function formatForApi(DatabaseNotification $n): array
    {
        $data = is_array($n->data) ? $n->data : [];

        return [
            'id'                    => (string) $n->id,
            'event_code'            => $n->event_code ?? ($data['event_code'] ?? null),
            'type'                  => $data['type'] ?? 'general',
            'title'                 => $data['title'] ?? 'Notifikasi',
            'assignment_no'         => $data['assignment_no'] ?? null,
            'shipping_session_id'   => $n->shipping_session_id ?? ($data['shipping_session_id'] ?? ($data['shipment_id'] ?? null)),
            'session_checkpoint_id' => $data['session_checkpoint_id'] ?? null,
            'checkpoint_sequence'   => isset($data['checkpoint_sequence']) ? (int) $data['checkpoint_sequence'] : null,
            'url'                   => array_key_exists('url', $data) ? $data['url'] : '/monitoring-checkpoint',
            'read_at'               => $n->read_at?->toISOString(),
            'created_at'            => $n->created_at?->toISOString(),
            'created_at_human'      => $n->created_at?->diffForHumans(),
        ];
    }

    /**
     * Latest notifications for web navbar dropdown.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function latestForWeb(User $user, int $limit = 20, string $defaultUrl = '/monitoring-checkpoint'): Collection
    {
        return $user->notifications()
            ->take($limit)
            ->get()
            ->map(fn (DatabaseNotification $n) => $this->formatForWeb($n, $defaultUrl));
    }

    /**
     * Cursor-paginated inbox for mobile API.
     *
     * @return array{unread_count: int, items: list<array<string, mixed>>, next_cursor: ?string, has_more: bool}
     */
    public function paginateCursor(
        User $user,
        ?string $cursor = null,
        int $limit = 20,
        bool $unreadOnly = false,
    ): array {
        $limit = max(1, min($limit, 50));

        $query = $user->notifications()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor);
            if ($decoded !== null) {
                [$cursorCreatedAt, $cursorId] = $decoded;
                $query->where(function ($q) use ($cursorCreatedAt, $cursorId) {
                    $q->where('created_at', '<', $cursorCreatedAt)
                        ->orWhere(function ($sub) use ($cursorCreatedAt, $cursorId) {
                            $sub->where('created_at', '=', $cursorCreatedAt)
                                ->where('id', '<', $cursorId);
                        });
                });
            }
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $pageItems = $hasMore ? $rows->slice(0, $limit)->values() : $rows->values();

        $nextCursor = null;
        if ($hasMore && $pageItems->isNotEmpty()) {
            /** @var DatabaseNotification $last */
            $last = $pageItems->last();
            $nextCursor = $this->encodeCursor(
                $last->created_at?->format('Y-m-d H:i:s.u') ?? now()->format('Y-m-d H:i:s.u'),
                (string) $last->id
            );
        }

        return [
            'unread_count' => $this->unreadCount($user),
            'items'        => $pageItems->map(fn (DatabaseNotification $n) => $this->formatForApi($n))->all(),
            'next_cursor'  => $nextCursor,
            'has_more'     => $hasMore,
        ];
    }

    public function unreadCount(User $user): int
    {
        return $user->unreadNotifications()->count();
    }

    public function markAsRead(User $user, string $notificationId): int
    {
        $notification = $user->notifications()->where('id', $notificationId)->firstOrFail();
        $notification->markAsRead();

        return $this->unreadCount($user);
    }

    public function markAllAsRead(User $user): int
    {
        $user->unreadNotifications()->update(['read_at' => now()]);

        return 0;
    }

    private function encodeCursor(string $createdAt, string $id): string
    {
        return base64_encode($createdAt . '|' . $id);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function decodeCursor(string $cursor): ?array
    {
        $raw = base64_decode($cursor, true);
        if (!is_string($raw) || !str_contains($raw, '|')) {
            return null;
        }

        [$createdAt, $id] = explode('|', $raw, 2);
        if ($createdAt === '' || $id === '') {
            return null;
        }

        return [$createdAt, $id];
    }
}

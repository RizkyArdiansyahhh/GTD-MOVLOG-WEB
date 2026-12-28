<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Services\Notifications\NotificationInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationApiController extends ApiController
{
    public function __construct(
        private readonly NotificationInboxService $inboxService,
    ) {}

    /**
     * GET /api/v1/notifications
     */
    public function index(Request $request): JsonResponse
    {
        $cursor = $request->query('cursor');
        $limit = (int) $request->query('limit', 20);
        $unreadOnly = filter_var($request->query('unread_only', false), FILTER_VALIDATE_BOOLEAN);

        $page = $this->inboxService->paginateCursor(
            user: $request->user(),
            cursor: is_string($cursor) ? $cursor : null,
            limit: $limit,
            unreadOnly: $unreadOnly,
        );

        return $this->success($page, 'Notifications retrieved successfully.');
    }

    /**
     * GET /api/v1/notifications/unread-count
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return $this->success([
            'unread_count' => $this->inboxService->unreadCount($request->user()),
        ], 'Unread count retrieved successfully.');
    }

    /**
     * POST /api/v1/notifications/{id}/read
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $unreadCount = $this->inboxService->markAsRead($request->user(), $id);

        return $this->success([
            'unread_count' => $unreadCount,
        ], 'Notification marked as read.');
    }

    /**
     * POST /api/v1/notifications/read-all
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $unreadCount = $this->inboxService->markAllAsRead($request->user());

        return $this->success([
            'unread_count' => $unreadCount,
        ], 'All notifications marked as read.');
    }
}

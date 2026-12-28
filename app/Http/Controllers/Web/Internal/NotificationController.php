<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Internal;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Services\Notifications\NotificationInboxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Internal notification inbox (bell in Navbar — internal roles).
 *
 * Mirrors the customer NotificationController read lifecycle exactly:
 * read_at null = unread, opening the dropdown does not mark as read,
 * read rows stay in the database (list is windowed, not deleted).
 */
class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationInboxService $inboxService,
    ) {}

    private function ensureInternalUser(Request $request): void
    {
        $user = $request->user();
        if (! $user || $user->hasRole(UserRole::Customer->value)) {
            abort(403, 'Unauthorized access to internal notifications.');
        }
    }

    /**
     * Get latest notifications and unread count for authenticated internal user.
     */
    public function index(Request $request): JsonResponse
    {
        $this->ensureInternalUser($request);
        $user = $request->user();

        return response()->json([
            'success'       => true,
            'unread_count'  => $this->inboxService->unreadCount($user),
            'notifications' => $this->inboxService->latestForWeb($user, 20),
        ]);
    }

    /**
     * Mark a specific notification as read.
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $this->ensureInternalUser($request);
        $unreadCount = $this->inboxService->markAsRead($request->user(), $id);

        return response()->json([
            'success'      => true,
            'unread_count' => $unreadCount,
        ]);
    }

    /**
     * Mark all unread notifications as read.
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $this->ensureInternalUser($request);
        $unreadCount = $this->inboxService->markAllAsRead($request->user());

        return response()->json([
            'success'      => true,
            'unread_count' => $unreadCount,
        ]);
    }
}

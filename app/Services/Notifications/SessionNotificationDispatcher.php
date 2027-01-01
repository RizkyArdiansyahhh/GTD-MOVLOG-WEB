<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCompleted;
use App\Events\ShippingSession\SessionCreated;
use App\Events\ShippingSession\SessionUpdated;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use Illuminate\Support\Facades\DB;

class SessionNotificationDispatcher
{
    public function isNewPipeline(): bool
    {
        return config('notifications.pipeline', 'legacy') === 'new';
    }

    public function dispatchCreated(ShippingSession $session, ?string $actorId = null): void
    {
        if (!$this->isNewPipeline()) {
            return;
        }

        $this->safeDispatch(fn () => SessionCreated::dispatch($session, $actorId, 'new'));
    }

    /**
     * @param  list<string>  $addedPicUserIds
     * @param  list<string>  $removedPicUserIds
     * @param  array<string, list<string>>  $removedStagesByUser
     * @param  array<string, list<string>>  $addedStagesByUser
     */
    public function dispatchAssigned(
        ShippingSession $session,
        string $batchUlid,
        array $addedPicUserIds,
        array $removedPicUserIds = [],
        ?string $actorId = null,
        array $removedStagesByUser = [],
        array $addedStagesByUser = [],
    ): void {
        if (!$this->isNewPipeline() || (empty($addedPicUserIds) && empty($removedPicUserIds))) {
            return;
        }

        $this->safeDispatch(
            fn () => SessionAssigned::dispatch(
                $session,
                $batchUlid,
                $addedPicUserIds,
                $removedPicUserIds,
                $actorId,
                'new',
                $removedStagesByUser,
                $addedStagesByUser,
            )
        );
    }

    public function dispatchUpdated(
        ShippingSession $session,
        SessionCheckpoint $completedCheckpoint,
        ?SessionCheckpoint $nextCheckpoint = null,
        ?string $actorId = null,
    ): void {
        if (!$this->isNewPipeline()) {
            return;
        }

        $this->safeDispatch(
            fn () => SessionUpdated::dispatch($session, $completedCheckpoint, $nextCheckpoint, $actorId, 'new')
        );
    }

    public function dispatchCompleted(
        ShippingSession $session,
        SessionCheckpoint $completedCheckpoint,
        ?string $actorId = null,
    ): void {
        if (!$this->isNewPipeline()) {
            return;
        }

        $this->safeDispatch(
            fn () => SessionCompleted::dispatch($session, $completedCheckpoint, $actorId, 'new')
        );
    }

    private function safeDispatch(callable $callback): void
    {
        DB::afterCommit(function () use ($callback): void {
            try {
                $callback();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}

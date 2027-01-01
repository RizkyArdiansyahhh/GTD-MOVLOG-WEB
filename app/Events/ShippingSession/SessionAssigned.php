<?php

declare(strict_types=1);

namespace App\Events\ShippingSession;

use App\Models\ShippingSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SessionAssigned implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param  list<string>  $addedPicUserIds
     * @param  list<string>  $removedPicUserIds
     * @param  array<string, list<string>>  $removedStagesByUser  Map of removed user_id => list of session_checkpoint_id
     * @param  array<string, list<string>>  $addedStagesByUser    Map of added user_id => list of session_checkpoint_id
     */
    public function __construct(
        public readonly ShippingSession $session,
        public readonly string $batchUlid,
        public readonly array $addedPicUserIds,
        public readonly array $removedPicUserIds = [],
        public readonly ?string $actorId = null,
        public readonly string $pipelineMode = 'legacy',
        public readonly array $removedStagesByUser = [],
        public readonly array $addedStagesByUser = [],
    ) {}
}

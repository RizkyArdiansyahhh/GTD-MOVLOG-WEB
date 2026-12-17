<?php

declare(strict_types=1);

namespace App\Events\ShippingSession;

use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SessionUpdated implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly ShippingSession $session,
        public readonly SessionCheckpoint $completedCheckpoint,
        public readonly ?SessionCheckpoint $nextCheckpoint = null,
        public readonly ?string $actorId = null,
        public readonly string $pipelineMode = 'legacy',
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use Illuminate\Support\Collection;

class SessionNotificationRecipientResolver
{
    /**
     * SESSION_CREATED: active users authorized to assign PICs (matching SesiPekerjaController::authorizeSuperAdmin
     * role names: super-admin variants + staff variants, plus shipping_sessions.update permission) and supervisor.
     * Field workers (checkpoints.update) and customers are excluded. Results are distinct per user.
     *
     * @return Collection<int, User>
     */
    public function forSessionCreated(ShippingSession $session, ?string $actorId = null): Collection
    {
        $assignerRoles = array_values(array_unique(array_merge(
            UserRole::picAssignerRoles(),
            [UserRole::Supervisor->value]
        )));

        $users = User::query()
            ->select('users.*')
            ->distinct()
            ->where('status', UserStatus::Active->value)
            ->where(function ($q) use ($assignerRoles) {
                $q->whereHas('roles', fn ($r) => $r->whereIn('name', $assignerRoles))
                    ->orWhereHas('permissions', fn ($p) => $p->where('name', 'shipping_sessions.update'));
            })
            ->get();

        return $this->excludeActor($users, $actorId);
    }

    /**
     * SESSION_ASSIGNED: only newly added PICs from diff, excluding actor.
     *
     * @param  list<string>  $addedPicUserIds
     * @return Collection<int, User>
     */
    public function forSessionAssigned(array $addedPicUserIds, ?string $actorId = null): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $addedPicUserIds))));
        if (empty($ids)) {
            return collect();
        }

        $users = User::query()
            ->where('status', UserStatus::Active->value)
            ->whereIn('id', $ids)
            ->get();

        return $this->excludeActor($users, $actorId);
    }

    /**
     * SESSION_UPDATED: active PICs on next checkpoint + Customer isolated by session.customer_id.
     * Supervisor/admin are NOT included in MVP.
     *
     * @return array{internal: Collection<int, User>, customer: Collection<int, User>}
     */
    public function forSessionUpdated(
        ShippingSession $session,
        ?SessionCheckpoint $nextCheckpoint = null,
        ?string $actorId = null,
    ): array {
        $internal = collect();
        if ($nextCheckpoint) {
            $picIds = SessionCheckpointPic::where('session_checkpoint_id', $nextCheckpoint->id)
                ->pluck('user_id')
                ->all();
            if (!empty($nextCheckpoint->pic_user_id)) {
                $picIds[] = (string) $nextCheckpoint->pic_user_id;
            }
            $picIds = array_values(array_unique(array_filter(array_map('strval', $picIds))));

            if (!empty($picIds)) {
                $internal = $this->excludeActor(
                    User::where('status', UserStatus::Active->value)->whereIn('id', $picIds)->get(),
                    $actorId
                );
            }
        }

        return [
            'internal' => $internal,
            'customer' => $this->resolveCustomerRecipients($session, $actorId),
        ];
    }

    /**
     * SESSION_COMPLETED: created_by + super-admin/supervisor + Customer isolated by session.customer_id.
     *
     * @return array{internal: Collection<int, User>, customer: Collection<int, User>}
     */
    public function forSessionCompleted(ShippingSession $session, ?string $actorId = null): array
    {
        $internal = User::query()
            ->where('status', UserStatus::Active->value)
            ->where(function ($q) use ($session) {
                $q->whereHas('roles', fn ($r) => $r->whereIn('name', [
                    UserRole::SuperAdmin->value,
                    UserRole::Supervisor->value,
                ]));
                if (!empty($session->created_by)) {
                    $q->orWhere('id', (string) $session->created_by);
                }
            })
            ->get();

        return [
            'internal' => $this->excludeActor($internal, $actorId),
            'customer' => $this->resolveCustomerRecipients($session, $actorId),
        ];
    }

    /**
     * Customer isolation consistent with ShippingSessionPolicy.
     *
     * @return Collection<int, User>
     */
    private function resolveCustomerRecipients(ShippingSession $session, ?string $actorId = null): Collection
    {
        if (empty($session->customer_id)) {
            return collect();
        }

        $customers = User::query()
            ->where('status', UserStatus::Active->value)
            ->where('customer_id', (string) $session->customer_id)
            ->whereHas('roles', fn ($r) => $r->where('name', UserRole::Customer->value))
            ->get();

        return $this->excludeActor($customers, $actorId);
    }

    /**
     * @param  Collection<int, User>  $users
     * @return Collection<int, User>
     */
    private function excludeActor(Collection $users, ?string $actorId): Collection
    {
        if ($actorId === null || $actorId === '') {
            return $users->unique('id')->values();
        }

        return $users
            ->filter(fn (User $u) => (string) $u->id !== (string) $actorId)
            ->unique('id')
            ->values();
    }
}

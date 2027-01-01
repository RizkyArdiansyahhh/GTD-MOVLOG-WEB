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
use Spatie\Permission\Models\Permission;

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
            UserRole::adminRoles(),
        )));

        $hasAssignPermission = Permission::where('name', 'shipping_sessions.update')->exists();

        $users = User::query()
            ->select('users.*')
            ->distinct()
            ->where('status', UserStatus::Active->value)
            ->where(function ($q) use ($assignerRoles, $hasAssignPermission) {
                $q->whereHas('roles', fn ($r) => $r->whereIn('name', $assignerRoles));
                if ($hasAssignPermission) {
                    $q->orWhere(fn ($sub) => $sub->permission('shipping_sessions.update'));
                }
            })
            ->get();

        return $this->excludeActor($users, $actorId);
    }

    /**
     * SESSION_ASSIGNED: only newly added PICs from diff, excluding actor.
     * When stage maps are supplied, excludes users who were only added and removed on the
     * exact same stage(s) (no-op).
     *
     * @param  list<string>  $addedPicUserIds
     * @param  array<string, list<string>>  $addedStagesByUser
     * @param  array<string, list<string>>  $removedStagesByUser
     * @return Collection<int, User>
     */
    public function forSessionAssigned(
        array $addedPicUserIds,
        ?string $actorId = null,
        array $addedStagesByUser = [],
        array $removedStagesByUser = [],
    ): Collection {
        $hasStageMaps = !empty($addedStagesByUser) || !empty($removedStagesByUser);
        if ($hasStageMaps) {
            $candidateIds = array_values(array_unique(array_filter(array_map(
                'strval',
                array_merge($addedPicUserIds, array_keys($addedStagesByUser))
            ))));

            $ids = [];
            foreach ($candidateIds as $uid) {
                $addedStages = array_values(array_unique(array_filter(array_map(
                    'strval',
                    (array) ($addedStagesByUser[$uid] ?? [])
                ))));
                $removedStages = array_values(array_unique(array_filter(array_map(
                    'strval',
                    (array) ($removedStagesByUser[$uid] ?? [])
                ))));

                if (!empty($addedStages)) {
                    if (!empty(array_diff($addedStages, $removedStages))) {
                        $ids[] = $uid;
                    }
                } elseif (in_array($uid, array_map('strval', $addedPicUserIds), true)) {
                    $ids[] = $uid;
                }
            }
        } else {
            $ids = array_values(array_unique(array_filter(array_map('strval', $addedPicUserIds))));
        }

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
     * SESSION_UNASSIGNED: active removed PICs from diff, excluding actor.
     * When stage maps (`$removedStagesByUser` / `$addedStagesByUser`) are supplied,
     * the same-batch exclusion applies ONLY when the PIC is removed and added on the
     * SAME stage (no-op); removal from a different stage is preserved.
     * Without stage maps, falls back to excluding anyone in `$addedPicUserIds`.
     *
     * @param  list<string>  $removedPicUserIds
     * @param  list<string>  $addedPicUserIds
     * @param  array<string, list<string>>  $removedStagesByUser
     * @param  array<string, list<string>>  $addedStagesByUser
     * @return Collection<int, User>
     */
    public function forSessionUnassigned(
        array $removedPicUserIds,
        array $addedPicUserIds = [],
        ?string $actorId = null,
        array $removedStagesByUser = [],
        array $addedStagesByUser = [],
    ): Collection {
        $hasStageMaps = !empty($removedStagesByUser) || !empty($addedStagesByUser);

        if ($hasStageMaps) {
            $candidateIds = array_values(array_unique(array_filter(array_map(
                'strval',
                array_merge($removedPicUserIds, array_keys($removedStagesByUser))
            ))));

            $removedIds = [];
            foreach ($candidateIds as $uid) {
                $removedStages = array_values(array_unique(array_filter(array_map(
                    'strval',
                    (array) ($removedStagesByUser[$uid] ?? [])
                ))));
                $addedStages = array_values(array_unique(array_filter(array_map(
                    'strval',
                    (array) ($addedStagesByUser[$uid] ?? [])
                ))));

                if (!empty($removedStages)) {
                    if (!empty(array_diff($removedStages, $addedStages))) {
                        $removedIds[] = $uid;
                    }
                } elseif (!in_array($uid, array_map('strval', $addedPicUserIds), true)) {
                    $removedIds[] = $uid;
                }
            }
        } else {
            $addedIds = array_values(array_unique(array_filter(array_map('strval', $addedPicUserIds))));
            $removedIds = array_values(array_diff(
                array_values(array_unique(array_filter(array_map('strval', $removedPicUserIds)))),
                $addedIds,
            ));
        }

        if (empty($removedIds)) {
            return collect();
        }

        $users = User::query()
            ->where('status', UserStatus::Active->value)
            ->whereIn('id', $removedIds)
            ->get();

        return $this->excludeActor($users, $actorId);
    }

    /**
     * SESSION_UPDATED: active PICs on next checkpoint (`next_pic`) + active monitors
     * (`monitor`, disjoint from `next_pic` so overlap receives only the `next_pic` copy)
     * + `internal` union (preserving exact recipient count & legacy superset parity)
     * + Customer isolated by session.customer_id, excluding actor.
     *
     * @return array{
     *     next_pic: Collection<int, User>,
     *     monitor: Collection<int, User>,
     *     internal: Collection<int, User>,
     *     customer: Collection<int, User>
     * }
     */
    public function forSessionUpdated(
        ShippingSession $session,
        ?SessionCheckpoint $nextCheckpoint = null,
        ?string $actorId = null,
    ): array {
        $picIds = [];
        if ($nextCheckpoint) {
            $picIds = SessionCheckpointPic::where('session_checkpoint_id', $nextCheckpoint->id)
                ->pluck('user_id')
                ->all();
            if (!empty($nextCheckpoint->pic_user_id)) {
                $picIds[] = (string) $nextCheckpoint->pic_user_id;
            }
            $picIds = array_values(array_unique(array_filter(array_map('strval', $picIds))));
        }

        $nextPics = empty($picIds)
            ? collect()
            : $this->excludeActor(
                User::query()
                    ->where('status', UserStatus::Active->value)
                    ->whereIn('id', $picIds)
                    ->get(),
                $actorId,
            );

        $nextPicIdSet = $nextPics->pluck('id')->map(fn ($id) => (string) $id)->all();

        $monitors = $this->excludeActor(
            User::query()
                ->select('users.*')
                ->distinct()
                ->where('status', UserStatus::Active->value)
                ->whereHas('roles', fn ($r) => $r->whereIn('name', UserRole::monitorRoles()))
                ->get(),
            $actorId,
        )->reject(fn (User $u) => in_array((string) $u->id, $nextPicIdSet, true))->values();

        return [
            'next_pic' => $nextPics,
            'monitor'  => $monitors,
            'internal' => $nextPics->concat($monitors)->unique('id')->values(),
            'customer' => $this->resolveCustomerRecipients($session, $actorId),
        ];
    }

    /**
     * SESSION_COMPLETED: active monitors (supervisor, staff, super-admin) + created_by
     * + Customer isolated by session.customer_id, excluding actor.
     *
     * @return array{internal: Collection<int, User>, customer: Collection<int, User>}
     */
    public function forSessionCompleted(ShippingSession $session, ?string $actorId = null): array
    {
        $internal = User::query()
            ->select('users.*')
            ->distinct()
            ->where('status', UserStatus::Active->value)
            ->where(function ($q) use ($session) {
                $q->whereHas('roles', fn ($r) => $r->whereIn('name', UserRole::monitorRoles()));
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

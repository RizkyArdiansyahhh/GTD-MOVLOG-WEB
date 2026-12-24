<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCompleted;
use App\Events\ShippingSession\SessionCreated;
use App\Events\ShippingSession\SessionUpdated;
use App\Listeners\DispatchSessionNotifications;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\NotificationDelivery;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\ShipmentCompleted;
use App\Notifications\ShipmentStageUpdated;
use App\Services\Notifications\NotificationWriterService;
use App\Services\Notifications\SessionNotificationDispatcher;
use App\Services\Notifications\SessionNotificationRecipientResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase1SessionNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customerA;
    private Customer $customerB;
    private User $customerUserA;
    private User $customerUserB;
    private User $superAdmin;
    private User $supervisor;
    private User $staffUser;
    private User $fieldWorker;
    private User $picUser1;
    private User $picUser2;

    protected function setUp(): void
    {
        parent::setUp();

        config(['notifications.pipeline' => 'new']);

        foreach ([
            UserRole::SuperAdmin->value,
            UserRole::Supervisor->value,
            UserRole::Staff->value,
            UserRole::FieldWorker->value,
            UserRole::Customer->value,
        ] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $checkpointsUpdate = Permission::firstOrCreate(['name' => 'checkpoints.update', 'guard_name' => 'web']);

        $suffix = Str::lower(Str::random(6));

        $this->customerA = Customer::create([
            'company_name' => "PT Alpha {$suffix}",
            'pic_name'     => 'Alpha PIC',
            'email'        => "alpha_{$suffix}@example.com",
            'phone'        => '0811111111',
        ]);

        $this->customerB = Customer::create([
            'company_name' => "PT Beta {$suffix}",
            'pic_name'     => 'Beta PIC',
            'email'        => "beta_{$suffix}@example.com",
            'phone'        => '0822222222',
        ]);

        $this->customerUserA = $this->makeUser("cust_a_{$suffix}@example.com", UserRole::Customer->value, $this->customerA->id);
        $this->customerUserB = $this->makeUser("cust_b_{$suffix}@example.com", UserRole::Customer->value, $this->customerB->id);
        $this->superAdmin = $this->makeUser("admin_{$suffix}@example.com", UserRole::SuperAdmin->value);
        $this->supervisor = $this->makeUser("sup_{$suffix}@example.com", UserRole::Supervisor->value);
        $this->staffUser = $this->makeUser("staff_{$suffix}@example.com", UserRole::Staff->value);
        $this->fieldWorker = $this->makeUser("fw_{$suffix}@example.com", UserRole::FieldWorker->value);
        $this->fieldWorker->givePermissionTo($checkpointsUpdate);

        $this->picUser1 = $this->makeUser("pic1_{$suffix}@example.com", UserRole::FieldWorker->value);
        $this->picUser2 = $this->makeUser("pic2_{$suffix}@example.com", UserRole::FieldWorker->value);
    }

    private function makeUser(string $email, string $role, ?string $customerId = null): User
    {
        $user = User::create([
            'customer_id'       => $customerId,
            'name'              => Str::before($email, '@'),
            'email'             => $email,
            'password'          => bcrypt('Secret123!'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeSession(string $suffix, ?User $creator = null): ShippingSession
    {
        return ShippingSession::create([
            'customer_id'    => $this->customerA->id,
            'created_by'     => ($creator ?? $this->supervisor)->id,
            'assignment_no'  => "LTR-P1-{$suffix}",
            'cargo_name'     => 'Excavator',
            'total_quantity' => 10,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);
    }

    public function test_should_dispatch_after_commit_does_not_dispatch_when_transaction_rolls_back(): void
    {
        Event::fake([SessionCreated::class]);
        $session = $this->makeSession('RB1');

        try {
            DB::transaction(function () use ($session): void {
                SessionCreated::dispatch($session, (string) $this->supervisor->id);
                throw new \RuntimeException('Simulated failure');
            });
        } catch (\RuntimeException) {
            // Expected rollback
        }

        Event::assertNotDispatched(SessionCreated::class);
    }

    public function test_recipient_resolver_for_session_created_targets_assigners_and_supervisor_and_excludes_field_worker_and_actor(): void
    {
        $assignPerm = Permission::firstOrCreate(['name' => 'shipping_sessions.update', 'guard_name' => 'web']);
        $this->staffUser->givePermissionTo($assignPerm);

        $session = $this->makeSession('CRE1', $this->superAdmin);
        $resolver = app(SessionNotificationRecipientResolver::class);

        $recipients = $resolver->forSessionCreated($session, (string) $this->superAdmin->id);
        $ids = $recipients->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame(count($ids), count(array_unique($ids)), 'Recipients must be distinct per user');
        $this->assertNotContains((string) $this->superAdmin->id, $ids, 'Actor must be excluded');
        $this->assertContains((string) $this->supervisor->id, $ids);
        $this->assertContains((string) $this->staffUser->id, $ids, 'Staff has authorizeSuperAdmin access to assign PICs');
        $this->assertNotContains((string) $this->fieldWorker->id, $ids, 'Field worker with checkpoints.update must not receive SESSION_CREATED');
        $this->assertNotContains((string) $this->customerUserA->id, $ids, 'Customer must not receive SESSION_CREATED');
    }

    public function test_recipient_resolver_for_session_assigned_uses_added_diff_only_and_excludes_actor(): void
    {
        $resolver = app(SessionNotificationRecipientResolver::class);

        $recipients = $resolver->forSessionAssigned(
            [(string) $this->picUser1->id, (string) $this->picUser2->id],
            (string) $this->picUser1->id,
        );
        $ids = $recipients->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame([(string) $this->picUser2->id], $ids);
        $this->assertSame([], $resolver->forSessionAssigned([], null)->all());
    }

    public function test_recipient_resolver_for_session_updated_targets_next_checkpoint_pics_and_isolated_customer(): void
    {
        $session = $this->makeSession('UPD1');
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Step 2']);
        $nextStage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $nextStage->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        $resolver = app(SessionNotificationRecipientResolver::class);
        $groups = $resolver->forSessionUpdated($session, $nextStage, (string) $this->picUser1->id);

        $internalIds = $groups['internal']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $customerIds = $groups['customer']->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertNotContains((string) $this->picUser1->id, $internalIds, 'Actor must be excluded');
        $this->assertContains((string) $this->picUser2->id, $internalIds);
        $this->assertContains((string) $this->superAdmin->id, $internalIds);
        $this->assertContains((string) $this->supervisor->id, $internalIds);
        $this->assertContains((string) $this->staffUser->id, $internalIds);
        $this->assertNotContains((string) $this->fieldWorker->id, $internalIds);

        $this->assertSame([(string) $this->customerUserA->id], $customerIds);
        $this->assertNotContains((string) $this->customerUserB->id, $customerIds);
    }

    public function test_recipient_resolver_for_session_completed_targets_creator_supervisor_admin_and_isolated_customer(): void
    {
        $session = $this->makeSession('CMP1', $this->fieldWorker);
        $resolver = app(SessionNotificationRecipientResolver::class);

        $groups = $resolver->forSessionCompleted($session, (string) $this->superAdmin->id);
        $internalIds = $groups['internal']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $customerIds = $groups['customer']->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertNotContains((string) $this->superAdmin->id, $internalIds);
        $this->assertContains((string) $this->supervisor->id, $internalIds);
        $this->assertContains((string) $this->staffUser->id, $internalIds);
        $this->assertContains((string) $this->fieldWorker->id, $internalIds);

        $this->assertSame([(string) $this->customerUserA->id], $customerIds);
        $this->assertNotContains((string) $this->customerUserB->id, $customerIds);
    }

    public function test_writer_service_is_idempotent_on_dedupe_key_and_writes_no_deliveries_without_devices(): void
    {
        $session = $this->makeSession('WRT1');
        $writer = app(NotificationWriterService::class);
        $dedupeKey = "SESSION_CREATED:{$session->id}:init:{$this->supervisor->id}";

        $first = $writer->writeOnce(
            recipient: $this->supervisor,
            eventCode: 'SESSION_CREATED',
            shippingSessionId: (string) $session->id,
            dedupeKey: $dedupeKey,
            data: ['title' => 'Test 1', 'type' => 'session_created'],
        );

        $second = $writer->writeOnce(
            recipient: $this->supervisor,
            eventCode: 'SESSION_CREATED',
            shippingSessionId: (string) $session->id,
            dedupeKey: $dedupeKey,
            data: ['title' => 'Test 1', 'type' => 'session_created'],
        );

        $this->assertTrue($first['inserted']);
        $this->assertFalse($second['inserted']);
        $this->assertSame($first['notification_id'], $second['notification_id']);
        $this->assertSame(0, $first['deliveries_created']);

        // Verify Eloquent morph relation $user->notifications finds the raw-inserted row
        $this->assertSame(1, $this->supervisor->notifications()->where('dedupe_key', $dedupeKey)->count());
    }

    public function test_writer_service_creates_pending_delivery_and_enforces_unique_device_constraint(): void
    {
        $session = $this->makeSession('DLV1');
        $device = UserDevice::upsertForUser(
            userId: (string) $this->picUser1->id,
            platform: 'android',
            pushId: 'fcm-token-' . Str::random(10),
        );

        $writer = app(NotificationWriterService::class);
        $dedupeKey = "SESSION_ASSIGNED:{$session->id}:batch1:{$this->picUser1->id}";

        // First write simulates crash before FCM dispatch: notification + pending delivery exist atomically
        $res1 = $writer->writeOnce(
            recipient: $this->picUser1,
            eventCode: 'SESSION_ASSIGNED',
            shippingSessionId: (string) $session->id,
            dedupeKey: $dedupeKey,
            data: ['title' => 'Assigned', 'type' => 'session_assigned'],
        );

        // Retry after crash hits dedupe_key conflict, yet pending delivery remains intact for FCM worker
        $res2 = $writer->writeOnce(
            recipient: $this->picUser1,
            eventCode: 'SESSION_ASSIGNED',
            shippingSessionId: (string) $session->id,
            dedupeKey: $dedupeKey,
            data: ['title' => 'Assigned', 'type' => 'session_assigned'],
        );

        $this->assertTrue($res1['inserted']);
        $this->assertSame(1, $res1['deliveries_created']);
        $this->assertFalse($res2['inserted']);
        $this->assertSame(0, $res2['deliveries_created']);

        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => $res1['notification_id'],
            'user_device_id'  => (string) $device->id,
            'channel'         => 'fcm',
            'status'          => NotificationDelivery::STATUS_PENDING,
        ]);

        // Direct duplicate insert on (notification_id, channel, user_device_id) must violate unique constraint
        $this->expectException(QueryException::class);
        NotificationDelivery::create([
            'notification_id' => $res1['notification_id'],
            'user_id'         => (string) $this->picUser1->id,
            'user_device_id'  => (string) $device->id,
            'channel'         => 'fcm',
            'status'          => NotificationDelivery::STATUS_PENDING,
        ]);
    }

    public function test_writer_service_expires_stale_pending_deliveries_past_ttl(): void
    {
        $session = $this->makeSession('TTL1');
        $device = UserDevice::upsertForUser(
            userId: (string) $this->picUser1->id,
            platform: 'android',
            pushId: 'fcm-ttl-' . Str::random(10),
        );

        $writer = app(NotificationWriterService::class);
        $res = $writer->writeOnce(
            recipient: $this->picUser1,
            eventCode: 'SESSION_ASSIGNED',
            shippingSessionId: (string) $session->id,
            dedupeKey: "SESSION_ASSIGNED:{$session->id}:ttl:{$this->picUser1->id}",
            data: ['title' => 'TTL', 'type' => 'session_assigned'],
        );

        DB::table('notification_deliveries')
            ->where('notification_id', $res['notification_id'])
            ->update(['created_at' => now()->subHours(25)]);

        $expiredCount = $writer->expireStaleDeliveries(86400);

        $this->assertSame(1, $expiredCount);
        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => $res['notification_id'],
            'user_device_id'  => (string) $device->id,
            'status'          => NotificationDelivery::STATUS_EXPIRED,
        ]);
    }

    public function test_assign_stage_diff_assignment_no_op_resave_sends_nothing(): void
    {
        Event::fake([SessionAssigned::class]);

        $session = $this->makeSession('ASG1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        // Initial assignment of picUser1 -> dispatches SessionAssigned with [picUser1]
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage->id}/assign", [
                'worker_ids' => [(string) $this->picUser1->id],
            ])
            ->assertRedirect();

        Event::assertDispatched(SessionAssigned::class, function (SessionAssigned $event): bool {
            return $event->addedPicUserIds === [(string) $this->picUser1->id]
                && $event->removedPicUserIds === [];
        });

        // Re-save without changes -> must NOT dispatch SessionAssigned
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage->id}/assign", [
                'worker_ids' => [(string) $this->picUser1->id],
            ])
            ->assertRedirect();

        Event::assertNotDispatched(SessionAssigned::class);

        // Replace picUser1 with picUser2 -> added=[picUser2], removed=[picUser1]
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage->id}/assign", [
                'worker_ids' => [(string) $this->picUser2->id],
            ])
            ->assertRedirect();

        Event::assertDispatched(SessionAssigned::class, function (SessionAssigned $event): bool {
            return $event->addedPicUserIds === [(string) $this->picUser2->id]
                && $event->removedPicUserIds === [(string) $this->picUser1->id];
        });
    }

    public function test_customer_parity_new_pipeline_sends_exactly_one_notification_per_event_without_observer_duplicates(): void
    {
        Notification::fake();

        $session = $this->makeSession('PAR1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Step 2']);

        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);

        // Observer status changes in 'new' pipeline must NOT fire legacy Notification::send
        $stage1->update(['status' => SessionCheckpointStatus::COMPLETED]);
        $session->update(['status' => ShippingSessionStatus::DELIVERED]);

        Notification::assertNothingSent();

        // New listener creates exactly 1 notification per event per Customer
        $listener = app(DispatchSessionNotifications::class);
        $listener->handle(new SessionUpdated($session->fresh(), $stage1->fresh(), $stage2->fresh(), (string) $this->picUser1->id, 'new'));
        $listener->handle(new SessionCompleted($session->fresh(), $stage2->fresh(), (string) $this->picUser2->id, 'new'));

        $updatedNotif = $this->customerUserA->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UPDATED')
            ->first();
        $completedNotif = $this->customerUserA->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_COMPLETED')
            ->first();

        $this->assertNotNull($updatedNotif);
        $this->assertNotNull($completedNotif);
        $this->assertSame(1, $this->customerUserA->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UPDATED')->count());
        $this->assertSame(1, $this->customerUserA->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_COMPLETED')->count());
        $this->assertSame(0, $this->customerUserB->notifications()->where('shipping_session_id', $session->id)->count());

        // Compare payload fields against legacy Notification classes (with combined SESSION_UPDATED title)
        $legacyStagePayload = (new ShipmentStageUpdated($session->fresh(), $stage1->fresh()))->toDatabase($this->customerUserA);
        $legacyCompletedPayload = (new ShipmentCompleted($session->fresh()))->toDatabase($this->customerUserA);

        foreach (['type', 'shipment_id', 'assignment_no', 'checkpoint_name', 'checkpoint_status', 'url'] as $key) {
            $this->assertSame($legacyStagePayload[$key], $updatedNotif->data[$key], "Mismatch on SESSION_UPDATED key '{$key}'");
        }
        $this->assertSame(
            "Cargo #{$session->assignment_no} has completed processing at Step 1 and is now at Step 2.",
            $updatedNotif->data['title']
        );
        $this->assertSame('Step 2', $updatedNotif->data['next_checkpoint_name']);

        foreach (['type', 'title', 'shipment_id', 'assignment_no', 'destination', 'url'] as $key) {
            $this->assertSame($legacyCompletedPayload[$key], $completedNotif->data[$key], "Mismatch on SESSION_COMPLETED key '{$key}'");
        }

        // Verify HandleInertiaRequests + CustomerLayout shared notification shape
        $inertiaMiddleware = app(\App\Http\Middleware\HandleInertiaRequests::class);
        $request = \Illuminate\Http\Request::create('/customer/dashboard', 'GET');
        $request->setUserResolver(fn () => $this->customerUserA->fresh());
        $shared = $inertiaMiddleware->share($request);

        $this->assertSame(2, $shared['notifications']['unread_count']);
        $latestTypes = collect($shared['notifications']['latest'])->pluck('type')->all();
        $latestUrls = collect($shared['notifications']['latest'])->pluck('url')->all();
        $this->assertContains('shipment_stage_updated', $latestTypes);
        $this->assertContains('shipment_completed', $latestTypes);
        $this->assertContains("/customer/monitoring-barang/{$session->id}", $latestUrls);
        $this->assertArrayHasKey('title', $shared['notifications']['latest'][0]);
        $this->assertArrayHasKey('assignment_no', $shared['notifications']['latest'][0]);
        $this->assertArrayHasKey('read_at', $shared['notifications']['latest'][0]);
        $this->assertArrayHasKey('created_at_human', $shared['notifications']['latest'][0]);
    }

    public function test_legacy_pipeline_flag_restores_observer_notifications_and_skips_new_listener(): void
    {
        config(['notifications.pipeline' => 'legacy']);
        Notification::fake();

        $session = $this->makeSession('LEG1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);

        $stage1->update(['status' => SessionCheckpointStatus::COMPLETED]);
        Notification::assertSentTo($this->customerUserA, ShipmentStageUpdated::class);

        $session->update(['status' => ShippingSessionStatus::DELIVERED]);
        Notification::assertSentTo($this->customerUserA, ShipmentCompleted::class);

        // New listener must no-op for events carrying pipelineMode = 'legacy'
        $listener = app(DispatchSessionNotifications::class);
        $listener->handle(new SessionCreated($session->fresh(), (string) $this->superAdmin->id, 'legacy'));

        $this->assertSame(
            0,
            DB::table('notifications')->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_CREATED')->count()
        );
    }

    public function test_legacy_pipeline_does_not_dispatch_domain_events_via_dispatcher(): void
    {
        config(['notifications.pipeline' => 'legacy']);
        Event::fake([SessionCreated::class, SessionAssigned::class, SessionUpdated::class, SessionCompleted::class]);

        $session = $this->makeSession('NODISP1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $dispatcher = app(SessionNotificationDispatcher::class);
        $dispatcher->dispatchCreated($session, (string) $this->superAdmin->id);
        $dispatcher->dispatchAssigned($session, (string) Str::ulid(), [(string) $this->picUser1->id], [], (string) $this->superAdmin->id);
        $dispatcher->dispatchUpdated($session, $stage1, null, (string) $this->picUser1->id);
        $dispatcher->dispatchCompleted($session, $stage1, (string) $this->picUser1->id);

        Event::assertNothingDispatched();
    }

    public function test_dispatcher_swallows_redis_failure_and_does_not_fail_business_flow(): void
    {
        config(['notifications.pipeline' => 'new']);
        // Force queue connection to an unreachable Redis port to simulate Redis outage
        config(['database.redis.broken_test' => [
            'host'     => '127.0.0.1',
            'port'     => 6399,
            'database' => 0,
            'timeout'  => 0.1,
        ]]);
        config(['queue.connections.broken_redis' => [
            'driver'     => 'redis',
            'connection' => 'broken_test',
            'queue'      => 'notifications',
        ]]);
        config(['notifications.queue_connection' => 'broken_redis']);

        $session = $this->makeSession('REDFAIL1');

        // Must NOT throw even though Redis is unreachable
        app(SessionNotificationDispatcher::class)->dispatchCreated($session, (string) $this->superAdmin->id);

        $this->assertDatabaseHas('shipping_sessions', ['id' => $session->id]);
    }

    public function test_listener_respects_event_pipeline_mode_even_if_config_flips_mid_flight(): void
    {
        // Queue event created while pipeline was 'new', then config flips to 'legacy' before worker processes it
        config(['notifications.pipeline' => 'legacy']);
        $session = $this->makeSession('MID1');

        $listener = app(DispatchSessionNotifications::class);
        $listener->handle(new SessionCreated($session, (string) $this->superAdmin->id, 'new'));

        $this->assertSame(
            1,
            $this->supervisor->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_CREATED')->count()
        );
    }

    public function test_dispatcher_in_explicit_transaction_swallows_redis_failure_after_commit_and_preserves_business_commit(): void
    {
        config(['notifications.pipeline' => 'new']);
        config(['database.redis.broken_tx_test' => [
            'host'     => '127.0.0.1',
            'port'     => 6399,
            'database' => 0,
            'timeout'  => 0.1,
        ]]);
        config(['queue.connections.broken_tx_redis' => [
            'driver'     => 'redis',
            'connection' => 'broken_tx_test',
            'queue'      => 'notifications',
        ]]);
        config(['notifications.queue_connection' => 'broken_tx_redis']);

        $session = DB::transaction(function (): ShippingSession {
            $created = $this->makeSession('TXRED1');
            app(SessionNotificationDispatcher::class)->dispatchCreated($created, (string) $this->superAdmin->id);

            return $created;
        });

        $this->assertDatabaseHas('shipping_sessions', [
            'id'            => $session->id,
            'assignment_no' => $session->assignment_no,
        ]);
    }

    public function test_recipient_resolver_for_session_created_includes_user_with_permission_via_custom_role(): void
    {
        $assignPerm = Permission::firstOrCreate(['name' => 'shipping_sessions.update', 'guard_name' => 'web']);
        $customRole = Role::firstOrCreate(['name' => 'custom-dispatcher', 'guard_name' => 'web']);
        $customRole->givePermissionTo($assignPerm);

        $customUser = $this->makeUser('custom_disp_' . Str::lower(Str::random(5)) . '@example.com', 'custom-dispatcher');

        $session = $this->makeSession('CUSTROLE1', $this->superAdmin);
        $recipients = app(SessionNotificationRecipientResolver::class)->forSessionCreated($session, (string) $this->superAdmin->id);
        $ids = $recipients->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertContains((string) $customUser->id, $ids);
    }

    public function test_pic_assigner_roles_matches_legacy_authorize_super_admin_role_set(): void
    {
        $expectedLegacySet = ['super-admin', 'Super Admin', 'Super-Admin', 'staff', 'Staff'];
        $actualSet = array_values(array_unique(UserRole::picAssignerRoles()));

        sort($expectedLegacySet);
        sort($actualSet);

        $this->assertSame($expectedLegacySet, $actualSet);
    }

    public function test_internal_recipient_parity_new_is_superset_of_legacy_excluding_actor(): void
    {
        $session = $this->makeSession('PARINT1', $this->fieldWorker);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Step 2']);
        $nextStage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $nextStage->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        $actorId = (string) $this->superAdmin->id;
        $legacySvc = app(\App\Services\InternalNotificationService::class);
        $resolver = app(SessionNotificationRecipientResolver::class);

        // 1. SESSION_CREATED: new ⊇ (legacy sessionOwners \ {actor})
        $legacyCreated = $legacySvc->sessionOwners()->pluck('id')->map(fn ($id) => (string) $id)->reject(fn ($id) => $id === $actorId)->all();
        $newCreated = $resolver->forSessionCreated($session, $actorId)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([], array_values(array_diff($legacyCreated, $newCreated)), 'SESSION_CREATED new must be superset of legacy sessionOwners minus actor');

        // 2. SESSION_UPDATED: new ⊇ (legacy monitors + next PICs \ {actor})
        $legacyMonitors = $legacySvc->monitors()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $legacyUpdated = array_values(array_diff(
            array_unique(array_merge($legacyMonitors, [(string) $this->picUser1->id, (string) $this->picUser2->id])),
            [$actorId]
        ));
        $newUpdated = $resolver->forSessionUpdated($session, $nextStage, $actorId)['internal']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([], array_values(array_diff($legacyUpdated, $newUpdated)), 'SESSION_UPDATED new must be superset of legacy monitors + next PICs minus actor');

        // 3. SESSION_COMPLETED: new ⊇ (legacy monitors \ {actor})
        $legacyCompleted = array_values(array_diff($legacyMonitors, [$actorId]));
        $newCompleted = $resolver->forSessionCompleted($session, $actorId)['internal']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([], array_values(array_diff($legacyCompleted, $newCompleted)), 'SESSION_COMPLETED new must be superset of legacy monitors minus actor');
        $this->assertContains((string) $this->fieldWorker->id, $newCompleted, 'SESSION_COMPLETED new also includes created_by');
    }

    public function test_internal_notification_urls_and_destination_text_match_legacy_conventions(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customerA->id,
            'created_by'     => $this->supervisor->id,
            'assignment_no'  => 'LTR/2026 09',
            'cargo_name'     => 'Excavator',
            'total_quantity' => 5,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Site Batubara, Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Step 2']);
        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
        ]);
        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $listener = app(DispatchSessionNotifications::class);
        $listener->handle(new SessionCreated($session, (string) $this->superAdmin->id, 'new'));
        $listener->handle(new SessionAssigned($session, (string) Str::ulid(), [(string) $this->picUser2->id], [], (string) $this->superAdmin->id, 'new'));
        $listener->handle(new SessionUpdated($session, $stage1, $stage2, (string) $this->superAdmin->id, 'new'));
        $listener->handle(new SessionCompleted($session, $stage2, (string) $this->superAdmin->id, 'new'));

        $expectedEncodedMonitoringUrl = '/monitoring-checkpoint/' . rawurlencode('LTR/2026 09');

        $createdNotif = $this->supervisor->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_CREATED')->first();
        $assignedNotif = $this->picUser2->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_ASSIGNED')->first();
        $updatedNotif = $this->supervisor->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UPDATED')->first();
        $completedInternalNotif = $this->supervisor->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_COMPLETED')->first();
        $completedCustomerNotif = $this->customerUserA->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_COMPLETED')->first();

        $this->assertSame("/sesi-pekerja/{$session->id}", $createdNotif->data['url']);
        $this->assertSame("/sesi-pekerja/{$session->id}", $assignedNotif->data['url']);
        $this->assertSame($expectedEncodedMonitoringUrl, $updatedNotif->data['url']);
        $this->assertSame($expectedEncodedMonitoringUrl, $completedInternalNotif->data['url']);

        // Verify human-readable destination in SESSION_COMPLETED (both internal and customer)
        $this->assertSame('Site Batubara, Balikpapan', $completedInternalNotif->data['destination']);
        $this->assertSame('Sesi #LTR/2026 09 telah selesai dan diterima di Site Batubara, Balikpapan.', $completedInternalNotif->data['title']);
        $this->assertSame('Site Batubara, Balikpapan', $completedCustomerNotif->data['destination']);
        $this->assertSame('Shipment #LTR/2026 09 has been completed and received at Site Batubara, Balikpapan.', $completedCustomerNotif->data['title']);
    }
}

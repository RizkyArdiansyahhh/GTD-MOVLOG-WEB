<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\DocumentStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Events\CheckpointProgressUpdated;
use App\Events\DocumentVerified;
use App\Events\Notifications\UserNotificationCreated;
use App\Events\Notifications\UserNotificationsRead;
use App\Events\ShipmentUpdated;
use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCreated;
use App\Events\ShippingSession\SessionUpdated;
use App\Listeners\DispatchSessionNotifications;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\NotificationDelivery;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\NotificationInboxService;
use App\Services\Notifications\NotificationRealtimeBroadcaster;
use App\Services\Notifications\NotificationWriterService;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase3RealtimeBroadcastTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;
    private User $superAdmin;
    private User $supervisor;
    private User $staffUser;
    private User $picUser;
    private User $inactiveStaff;
    private User $customerUser;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            UserRole::SuperAdmin->value,
            UserRole::Supervisor->value,
            UserRole::Staff->value,
            UserRole::FieldWorker->value,
            UserRole::Customer->value,
        ] as $roleName) {
            Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        }

        $sfx = Str::lower(Str::random(6));
        $this->customer = Customer::create([
            'company_name' => "PT Phase3 {$sfx}",
            'pic_name'     => 'Customer PIC',
            'email'        => "cust_p3_{$sfx}@example.com",
            'phone'        => '0813000000',
        ]);

        $this->superAdmin = $this->makeUser("adm_p3_{$sfx}@example.com", UserRole::SuperAdmin->value);
        $this->supervisor = $this->makeUser("sup_p3_{$sfx}@example.com", UserRole::Supervisor->value);
        $this->staffUser = $this->makeUser("stf_p3_{$sfx}@example.com", UserRole::Staff->value);
        $this->picUser = $this->makeUser("pic_p3_{$sfx}@example.com", UserRole::FieldWorker->value);
        $this->inactiveStaff = $this->makeUser("inact_p3_{$sfx}@example.com", UserRole::Staff->value, UserStatus::Inactive);
        $this->customerUser = $this->makeUser("cusr_p3_{$sfx}@example.com", UserRole::Customer->value, UserStatus::Active, (string) $this->customer->id);
    }

    private function makeUser(
        string $email,
        string $role,
        UserStatus $status = UserStatus::Active,
        ?string $customerId = null,
    ): User {
        $user = User::create([
            'customer_id'       => $customerId,
            'name'              => Str::before($email, '@'),
            'email'             => $email,
            'password'          => bcrypt('Secret123!'),
            'status'            => $status,
            'email_verified_at' => now(),
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeSession(string $suffix): ShippingSession
    {
        return ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => "LTR-P3-{$suffix}",
            'cargo_name'     => 'Confidential Heavy Cargo',
            'total_quantity' => 5,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);
    }

    public function test_testing_environment_forces_non_network_broadcast_and_realtime_disabled(): void
    {
        $manager = app(BroadcastManager::class);
        $this->assertTrue(in_array(config('broadcasting.default'), [null, 'null'], true));
        $this->assertInstanceOf(NullBroadcaster::class, $manager->driver());
        $this->assertFalse((bool) config('notifications.realtime_enabled'));
        $this->assertFalse((bool) config('broadcasting.legacy_customer_events_enabled'));
    }

    public function test_users_channel_authorization_allows_active_owner_and_rejects_other_inactive_and_guest(): void
    {
        // Configure fake Reverb credentials strictly inside this test (no network call — Pusher auth is local HMAC)
        config([
            'broadcasting.default'                   => 'reverb',
            'broadcasting.connections.reverb.key'    => 'test-fake-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-fake-reverb-secret',
            'broadcasting.connections.reverb.app_id' => '999999',
        ]);

        // Reset cached default broadcaster and reload channels.php onto reverb driver
        $manager = app(BroadcastManager::class);
        $manager->forgetDrivers();
        require base_path('routes/channels.php');

        $ownerChannel = "private-users.{$this->staffUser->id}";

        // 1. Active owner -> 200 with Pusher/Reverb HMAC auth payload
        $this->actingAs($this->staffUser)
            ->post('/broadcasting/auth', [
                'socket_id'    => '12345.67890',
                'channel_name' => $ownerChannel,
            ])
            ->assertOk()
            ->assertJsonStructure(['auth']);

        // 2. Another user trying to subscribe to staffUser's channel -> 403
        $this->actingAs($this->supervisor)
            ->post('/broadcasting/auth', [
                'socket_id'    => '12345.67890',
                'channel_name' => $ownerChannel,
            ])
            ->assertForbidden();

        // 3. Inactive owner -> rejected (EnsureUserIsActive logs out & redirects; channel callback also returns false)
        $inactiveChannel = "private-users.{$this->inactiveStaff->id}";
        $inactiveResp = $this->actingAs($this->inactiveStaff)
            ->post('/broadcasting/auth', [
                'socket_id'    => '12345.67890',
                'channel_name' => $inactiveChannel,
            ]);
        $this->assertNotSame(200, $inactiveResp->getStatusCode(), 'Inactive user must not be authorized for private channel');

        // 4. Guest (unauthenticated) -> 403
        $this->app['auth']->forgetGuards();
        $this->post('/broadcasting/auth', [
            'socket_id'    => '12345.67890',
            'channel_name' => $ownerChannel,
        ])->assertForbidden();
    }

    public function test_broadcasts_created_only_on_fresh_insert_with_safe_inbox_payload_and_skips_legacy_and_customer(): void
    {
        config([
            'notifications.pipeline'         => 'new',
            'notifications.realtime_enabled' => true,
            'notifications.queue_connection' => 'sync',
        ]);

        Event::fake([UserNotificationCreated::class]);

        $session = $this->makeSession('CRT1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']);
        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
        ]);
        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $listener = app(DispatchSessionNotifications::class);
        $event = new SessionUpdated($session, $stage1, $stage2, (string) $this->superAdmin->id, 'new');
        $listener->handle($event);

        // Staff (monitor) receives UserNotificationCreated on private-users.{id} with exact safe keys
        Event::assertDispatched(UserNotificationCreated::class, function (UserNotificationCreated $e): bool {
            if ($e->recipientUserId !== (string) $this->staffUser->id) {
                return false;
            }

            $channels = array_map(fn ($ch) => $ch->name, $e->broadcastOn());
            if ($channels !== ["private-users.{$this->staffUser->id}"]) {
                return false;
            }

            if ($e->broadcastAs() !== 'notification.created') {
                return false;
            }

            $with = $e->broadcastWith();
            $this->assertSame(['notification', 'unread_count'], array_keys($with));
            $this->assertSame(
                ['id', 'type', 'title', 'assignment_no', 'url', 'read_at', 'created_at', 'created_at_human'],
                array_keys($with['notification'])
            );
            $this->assertGreaterThanOrEqual(1, $with['unread_count']);

            // Must not leak sensitive cargo/user/customer fields
            $serialized = json_encode($with);
            $this->assertStringNotContainsString('Confidential Heavy Cargo', (string) $serialized);
            $this->assertStringNotContainsString('password', (string) $serialized);
            $this->assertStringNotContainsString($this->customerUser->email, (string) $serialized);

            return true;
        });

        // Customer is out of scope for Phase 3a (internal only)
        Event::assertNotDispatched(UserNotificationCreated::class, function (UserNotificationCreated $e): bool {
            return $e->recipientUserId === (string) $this->customerUser->id;
        });

        // Replay of the exact same SessionUpdated event hits dedupe_key (inserted=false) -> ZERO broadcasts
        Event::fake([UserNotificationCreated::class]);
        $listener->handle($event);
        Event::assertNotDispatched(UserNotificationCreated::class);

        // Legacy pipeline must NOT broadcast anything
        config(['notifications.pipeline' => 'legacy']);
        Event::fake([UserNotificationCreated::class]);
        $sessionLegacy = $this->makeSession('LEG1');
        $listener->handle(new SessionCreated($sessionLegacy, (string) $this->superAdmin->id, 'legacy'));
        Event::assertNotDispatched(UserNotificationCreated::class);
    }

    public function test_broadcaster_failure_never_breaks_notification_write_fcm_delivery_or_mark_read_response(): void
    {
        config([
            'notifications.pipeline'         => 'new',
            'notifications.realtime_enabled' => true,
            'notifications.fcm_enabled'      => true,
            'notifications.queue_connection' => 'sync',
            'broadcasting.default'           => 'failing_reverb',
        ]);

        // Register a throwing broadcaster driver simulating Reverb downtime
        app(BroadcastManager::class)->extend('failing_reverb', function () {
            return new class extends Broadcaster {
                public function auth($request) {}
                public function validAuthenticationResponse($request, $result) {}
                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    throw new BroadcastException('Simulated Reverb connection refused');
                }
            };
        });
        config(['broadcasting.connections.failing_reverb' => ['driver' => 'failing_reverb']]);
        app(BroadcastManager::class)->forgetDrivers();

        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-p3-fail-' . Str::random(8));
        $fcmCalls = 0;
        $this->app->instance(FcmClientInterface::class, new class($fcmCalls) implements FcmClientInterface {
            public function __construct(public int &$calls) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls++;

                return FcmSendResult::ok('projects/gtd/messages/p3-ok');
            }
        });

        $session = $this->makeSession('FAIL1');
        $batchUlid = (string) Str::ulid();

        // 1. Listener write + FCM must both succeed even though Reverb throws
        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($session, $batchUlid, [(string) $this->picUser->id], [], (string) $this->superAdmin->id, 'new')
        );

        $notif = $this->picUser->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_ASSIGNED')
            ->first();

        $this->assertNotNull($notif, 'Notification row must still be saved when Reverb fails');
        $this->assertSame(1, $fcmCalls, 'FCM delivery must still proceed when Reverb fails');
        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => (string) $notif->id,
            'user_device_id'  => (string) $device->id,
            'status'          => NotificationDelivery::STATUS_SENT,
        ]);

        // 2. Mark-read HTTP endpoint must still return 200 OK & persist read_at even when deferred broadcast throws
        $this->actingAs($this->picUser)
            ->postJson("/notifications/{$notif->id}/read")
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($notif->fresh()->read_at);
    }

    public function test_mark_read_and_mark_all_read_dispatch_user_notifications_read_event_with_accurate_payload(): void
    {
        config([
            'notifications.pipeline'         => 'new',
            'notifications.realtime_enabled' => true,
        ]);

        $session = $this->makeSession('RD1');
        $writer = app(NotificationWriterService::class);

        $n1 = $writer->writeOnce(
            recipient: $this->staffUser,
            eventCode: 'SESSION_CREATED',
            shippingSessionId: (string) $session->id,
            dedupeKey: "P3:RD1:{$session->id}:1:{$this->staffUser->id}",
            data: ['type' => 'session_created', 'title' => 'Notif 1', 'url' => "/sesi-pekerja/{$session->id}"],
        );
        $n2 = $writer->writeOnce(
            recipient: $this->staffUser,
            eventCode: 'SESSION_CREATED',
            shippingSessionId: (string) $session->id,
            dedupeKey: "P3:RD1:{$session->id}:2:{$this->staffUser->id}",
            data: ['type' => 'session_created', 'title' => 'Notif 2', 'url' => "/sesi-pekerja/{$session->id}"],
        );

        $initialUnread = $this->staffUser->unreadNotifications()->count();

        // Single mark-as-read
        Event::fake([UserNotificationsRead::class]);
        $this->actingAs($this->staffUser)
            ->postJson("/notifications/{$n1['notification_id']}/read")
            ->assertOk()
            ->assertJsonPath('unread_count', $initialUnread - 1);

        Event::assertDispatched(UserNotificationsRead::class, function (UserNotificationsRead $e) use ($n1, $initialUnread): bool {
            $with = $e->broadcastWith();
            $this->assertSame(['all', 'ids', 'read_at', 'unread_count'], array_keys($with));
            $this->assertSame('notifications.read', $e->broadcastAs());
            $this->assertSame(["private-users.{$this->staffUser->id}"], array_map(fn ($c) => $c->name, $e->broadcastOn()));

            return $e->userId === (string) $this->staffUser->id
                && $with['all'] === false
                && $with['ids'] === [$n1['notification_id']]
                && $with['unread_count'] === ($initialUnread - 1)
                && is_string($with['read_at']) && $with['read_at'] !== '';
        });

        // Mark all as read
        Event::fake([UserNotificationsRead::class]);
        $this->actingAs($this->staffUser)
            ->postJson('/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('unread_count', 0);

        Event::assertDispatched(UserNotificationsRead::class, function (UserNotificationsRead $e): bool {
            $with = $e->broadcastWith();

            return $e->userId === (string) $this->staffUser->id
                && $with['all'] === true
                && $with['ids'] === []
                && $with['unread_count'] === 0;
        });

        // On legacy pipeline, mark-read must NOT dispatch UserNotificationsRead
        config(['notifications.pipeline' => 'legacy']);
        Event::fake([UserNotificationsRead::class]);
        $this->actingAs($this->staffUser)
            ->postJson("/notifications/{$n2['notification_id']}/read")
            ->assertOk();
        Event::assertNotDispatched(UserNotificationsRead::class);
    }

    public function test_legacy_customer_broadcast_events_are_suppressed_when_flag_is_false(): void
    {
        $broadcastCalls = [];
        app(BroadcastManager::class)->extend('spy_reverb', function () use (&$broadcastCalls) {
            return new class($broadcastCalls) extends Broadcaster {
                public function __construct(public array &$calls) {}
                public function auth($request) {}
                public function validAuthenticationResponse($request, $result) {}
                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    $this->calls[] = compact('channels', 'event', 'payload');
                }
            };
        });
        config([
            'broadcasting.default'                        => 'spy_reverb',
            'broadcasting.connections.spy_reverb'         => ['driver' => 'spy_reverb'],
            'broadcasting.legacy_customer_events_enabled' => false,
        ]);
        app(BroadcastManager::class)->forgetDrivers();

        $session = $this->makeSession('LEGGUARD');
        $cp = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        $docType = DocumentType::firstOrCreate(['name' => 'COO'], ['description' => 'Origin']);
        $doc = Document::create([
            'assignment_no_ref'   => $session->assignment_no,
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $session->id,
            'document_type_id'    => $docType->id,
            'document_data'       => ['rows' => []],
            'file_name'           => 'coo.pdf',
            'file_path'           => 'docs/coo.pdf',
            'status'              => DocumentStatus::VERIFIED->value,
            'uploaded_by'         => $this->superAdmin->id,
        ]);

        $evShipment = new ShipmentUpdated($session, (string) $this->customer->id, 'Updated');
        $evCheckpoint = new CheckpointProgressUpdated($stage, (string) $session->id, (string) $this->customer->id, 50);
        $evDoc = new DocumentVerified($doc, (string) $this->customer->id, $session->assignment_no);

        $this->assertFalse($evShipment->broadcastWhen());
        $this->assertFalse($evCheckpoint->broadcastWhen());
        $this->assertFalse($evDoc->broadcastWhen());

        broadcast($evShipment);
        broadcast($evCheckpoint);
        broadcast($evDoc);

        $this->assertSame([], $broadcastCalls, 'Legacy customer broadcast events must NOT be sent when legacy_customer_events_enabled is false');
    }

    public function test_slow_and_failing_broadcaster_does_not_delay_fcm_and_attempts_only_once_per_execution(): void
    {
        config([
            'notifications.pipeline'         => 'new',
            'notifications.realtime_enabled' => true,
            'notifications.fcm_enabled'      => true,
            'notifications.queue_connection' => 'sync',
            'broadcasting.default'           => 'slow_failing_reverb',
        ]);

        $timeline = [];
        $broadcastAttempts = 0;

        app(BroadcastManager::class)->extend('slow_failing_reverb', function () use (&$timeline, &$broadcastAttempts) {
            return new class($timeline, $broadcastAttempts) extends Broadcaster {
                public function __construct(public array &$timeline, public int &$attempts) {}
                public function auth($request) {}
                public function validAuthenticationResponse($request, $result) {}
                public function broadcast(array $channels, $event, array $payload = []): void
                {
                    $this->attempts++;
                    $this->timeline[] = 'broadcast';
                    usleep(50_000);
                    throw new BroadcastException('Simulated slow Reverb failure');
                }
            };
        });
        config(['broadcasting.connections.slow_failing_reverb' => ['driver' => 'slow_failing_reverb']]);
        app(BroadcastManager::class)->forgetDrivers();

        $sfx = Str::lower(Str::random(5));
        $pics = [
            $this->picUser,
            $this->makeUser("pic2_p3_{$sfx}@example.com", UserRole::FieldWorker->value),
            $this->makeUser("pic3_p3_{$sfx}@example.com", UserRole::FieldWorker->value),
            $this->makeUser("pic4_p3_{$sfx}@example.com", UserRole::FieldWorker->value),
        ];
        foreach ($pics as $idx => $pic) {
            UserDevice::upsertForUser((string) $pic->id, 'android', "tok-p3-ord-{$idx}-{$sfx}");
        }

        $fcmCalls = 0;
        $this->app->instance(FcmClientInterface::class, new class($fcmCalls, $timeline) implements FcmClientInterface {
            public function __construct(public int &$calls, public array &$timeline) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls++;
                $this->timeline[] = 'fcm';

                return FcmSendResult::ok('projects/gtd/messages/p3-ord-' . $this->calls);
            }
        });

        $reportedBroadcastErrors = 0;
        /** @var \Illuminate\Foundation\Exceptions\Handler $handler */
        $handler = $this->app->make(ExceptionHandler::class);
        $handler->reportable(function (BroadcastException $e) use (&$reportedBroadcastErrors): bool {
            $reportedBroadcastErrors++;

            return false;
        });

        $session = $this->makeSession('ORD1');
        $batchUlid = (string) Str::ulid();
        $picIds = array_map(fn (User $u) => (string) $u->id, $pics);

        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($session, $batchUlid, $picIds, [], (string) $this->superAdmin->id, 'new')
        );

        // All 4 FCM deliveries ran BEFORE the single slow/failing broadcast attempt
        $this->assertSame(4, $fcmCalls);
        $this->assertSame(1, $broadcastAttempts, 'Must stop broadcasting after first failure in a single listener execution');
        $this->assertSame(1, $reportedBroadcastErrors, 'report($e) must be invoked only once per failed execution');
        $this->assertSame(['fcm', 'fcm', 'fcm', 'fcm', 'broadcast'], $timeline);

        foreach ($pics as $pic) {
            $this->assertDatabaseHas('notifications', [
                'notifiable_id'       => (string) $pic->id,
                'shipping_session_id' => (string) $session->id,
                'event_code'          => 'SESSION_ASSIGNED',
            ]);
        }
    }

    public function test_directly_throwing_realtime_broadcaster_skips_remaining_and_reports_once(): void
    {
        config([
            'notifications.pipeline'         => 'new',
            'notifications.realtime_enabled' => true,
            'notifications.fcm_enabled'      => true,
            'notifications.queue_connection' => 'sync',
        ]);

        $timeline = [];
        $broadcasterCalls = 0;

        $this->app->instance(
            NotificationRealtimeBroadcaster::class,
            new class(app(NotificationInboxService::class), $timeline, $broadcasterCalls) extends NotificationRealtimeBroadcaster {
                public function __construct(
                    NotificationInboxService $inboxService,
                    public array &$timeline,
                    public int &$calls,
                ) {
                    parent::__construct($inboxService);
                }

                public function broadcastCreated(User $recipient, string $notificationId, string $pipelineMode = 'new'): bool
                {
                    $this->calls++;
                    $this->timeline[] = 'broadcast';
                    throw new \RuntimeException('Unexpected broadcaster crash');
                }
            }
        );

        $sfx = Str::lower(Str::random(5));
        $pics = [
            $this->picUser,
            $this->makeUser("picb2_p3_{$sfx}@example.com", UserRole::FieldWorker->value),
            $this->makeUser("picb3_p3_{$sfx}@example.com", UserRole::FieldWorker->value),
        ];
        foreach ($pics as $idx => $pic) {
            UserDevice::upsertForUser((string) $pic->id, 'android', "tok-p3-thr-{$idx}-{$sfx}");
        }

        $fcmCalls = 0;
        $this->app->instance(FcmClientInterface::class, new class($fcmCalls, $timeline) implements FcmClientInterface {
            public function __construct(public int &$calls, public array &$timeline) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls++;
                $this->timeline[] = 'fcm';

                return FcmSendResult::ok('projects/gtd/messages/p3-thr-' . $this->calls);
            }
        });

        $reportedRuntimeErrors = 0;
        /** @var \Illuminate\Foundation\Exceptions\Handler $handler */
        $handler = $this->app->make(ExceptionHandler::class);
        $handler->reportable(function (\RuntimeException $e) use (&$reportedRuntimeErrors): bool {
            if ($e->getMessage() === 'Unexpected broadcaster crash') {
                $reportedRuntimeErrors++;

                return false;
            }

            return true;
        });

        $session = $this->makeSession('THR1');
        $batchUlid = (string) Str::ulid();

        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned(
                $session,
                $batchUlid,
                array_map(fn (User $u) => (string) $u->id, $pics),
                [],
                (string) $this->superAdmin->id,
                'new'
            )
        );

        $this->assertSame(3, $fcmCalls);
        $this->assertSame(1, $broadcasterCalls);
        $this->assertSame(1, $reportedRuntimeErrors);
        $this->assertSame(['fcm', 'fcm', 'fcm', 'broadcast'], $timeline);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Events\ShippingSession\SessionAssigned;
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
use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\SessionNotificationDispatcher;
use App\Services\Notifications\SessionNotificationRecipientResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase2cPicNotificationsTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;
    private User $superAdmin;
    private User $supervisor;
    private User $staffUser;
    private User $picUser1;
    private User $picUser2;
    private User $inactivePic;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'notifications.pipeline'         => 'new',
            'notifications.fcm_enabled'      => true,
            'notifications.queue_connection' => 'sync',
        ]);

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
            'company_name' => "PT Phase2c {$sfx}",
            'pic_name'     => 'Customer PIC',
            'email'        => "cust_2c_{$sfx}@example.com",
            'phone'        => '0812000000',
        ]);

        $this->superAdmin = $this->makeUser("adm_2c_{$sfx}@example.com", UserRole::SuperAdmin->value);
        $this->supervisor = $this->makeUser("sup_2c_{$sfx}@example.com", UserRole::Supervisor->value);
        $this->staffUser = $this->makeUser("stf_2c_{$sfx}@example.com", UserRole::Staff->value);
        $this->picUser1 = $this->makeUser("pic1_2c_{$sfx}@example.com", UserRole::FieldWorker->value);
        $this->picUser2 = $this->makeUser("pic2_2c_{$sfx}@example.com", UserRole::FieldWorker->value);
        $this->inactivePic = $this->makeUser("inact_2c_{$sfx}@example.com", UserRole::FieldWorker->value, UserStatus::Inactive);
    }

    private function makeUser(string $email, string $role, UserStatus $status = UserStatus::Active): User
    {
        $user = User::create([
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
            'assignment_no'  => "LTR-2C-{$suffix}",
            'cargo_name'     => 'Excavator',
            'total_quantity' => 5,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);
    }

    public function test_session_updated_differentiates_next_pic_vs_monitor_and_overlap_receives_single_next_pic_notification(): void
    {
        $session = $this->makeSession('UPD1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']);

        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
        ]);

        // supervisor is BOTH a monitor role AND assigned as next_pic on stage2 (overlap case)
        // picUser2 is next_pic only; staffUser is monitor only; superAdmin is actor (excluded)
        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage2->id,
            'user_id'               => $this->supervisor->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        $resolver = app(SessionNotificationRecipientResolver::class);
        $groups = $resolver->forSessionUpdated($session, $stage2, (string) $this->superAdmin->id);

        $nextPicIds = $groups['next_pic']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $monitorIds = $groups['monitor']->pluck('id')->map(fn ($id) => (string) $id)->all();
        $internalIds = $groups['internal']->pluck('id')->map(fn ($id) => (string) $id)->all();

        // Overlap user (supervisor) is ONLY in next_pic, NOT in monitor
        $this->assertContains((string) $this->picUser2->id, $nextPicIds);
        $this->assertContains((string) $this->supervisor->id, $nextPicIds);
        $this->assertNotContains((string) $this->supervisor->id, $monitorIds);
        $this->assertContains((string) $this->staffUser->id, $monitorIds);
        $this->assertNotContains((string) $this->superAdmin->id, $internalIds);

        // Disjoint groups whose union equals internal (exact count unchanged)
        $this->assertSame([], array_values(array_intersect($nextPicIds, $monitorIds)));
        $this->assertSame(count($nextPicIds) + count($monitorIds), count($internalIds));

        // Execute listener and verify exact text, dedupe_key, and single notification for overlap user
        app(DispatchSessionNotifications::class)->handle(
            new SessionUpdated($session, $stage1, $stage2, (string) $this->superAdmin->id, 'new')
        );

        $expectedNextPicText = "Tahap {$cp2->name} pada sesi #{$session->assignment_no} siap Anda kerjakan.";
        $expectedMonitorText = "Tahap {$cp1->name} selesai. Sesi {$session->assignment_no} berlanjut ke {$cp2->name}.";

        $pic2Notifs = $this->picUser2->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UPDATED')->get();
        $this->assertCount(1, $pic2Notifs);
        $this->assertSame($expectedNextPicText, $pic2Notifs->first()->data['title']);
        $this->assertSame("SESSION_UPDATED:{$session->id}:stage_1:{$this->picUser2->id}", $pic2Notifs->first()->dedupe_key);

        // Overlap user (supervisor) receives EXACTLY ONE notification — the next_pic action version
        $supNotifs = $this->supervisor->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UPDATED')->get();
        $this->assertCount(1, $supNotifs);
        $this->assertSame($expectedNextPicText, $supNotifs->first()->data['title']);
        $this->assertSame("SESSION_UPDATED:{$session->id}:stage_1:{$this->supervisor->id}", $supNotifs->first()->dedupe_key);

        // Monitor-only user (staffUser) receives existing informational copy
        $staffNotifs = $this->staffUser->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UPDATED')->get();
        $this->assertCount(1, $staffNotifs);
        $this->assertSame($expectedMonitorText, $staffNotifs->first()->data['title']);
        $this->assertSame("SESSION_UPDATED:{$session->id}:stage_1:{$this->staffUser->id}", $staffNotifs->first()->dedupe_key);

        // Verify English translation keys also exist
        $this->assertSame(
            "Stage {$cp2->name} on session #{$session->assignment_no} is ready for you to work on.",
            __('notifications.internal.session_updated_pic', ['next_stage' => $cp2->name, 'assignment_no' => $session->assignment_no], 'en')
        );
        $this->assertSame(
            "Your assignment on session #{$session->assignment_no} has been revoked.",
            __('notifications.internal.session_unassigned', ['assignment_no' => $session->assignment_no], 'en')
        );
    }

    public function test_resolver_for_session_unassigned_excludes_inactive_actor_and_same_batch_added(): void
    {
        $resolver = app(SessionNotificationRecipientResolver::class);

        $recipients = $resolver->forSessionUnassigned(
            removedPicUserIds: [
                (string) $this->picUser1->id,
                (string) $this->picUser2->id,
                (string) $this->inactivePic->id,
                (string) $this->superAdmin->id,
            ],
            addedPicUserIds: [(string) $this->picUser2->id],
            actorId: (string) $this->superAdmin->id,
        );

        $ids = $recipients->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->assertSame([(string) $this->picUser1->id], $ids);
        $this->assertSame([], $resolver->forSessionUnassigned([], [], null)->all());
    }

    public function test_pure_removal_dispatches_and_writes_session_unassigned_notification_and_fcm_payload(): void
    {
        $session = $this->makeSession('REM1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage->id,
            'user_id'               => $this->picUser1->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        // 1. Controller pure removal ([picUser1, picUser2] -> [picUser1]) must dispatch SessionAssigned
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage->id}/assign", [
                'worker_ids' => [(string) $this->picUser1->id],
            ])
            ->assertRedirect();

        Event::assertDispatched(SessionAssigned::class, function (SessionAssigned $event): bool {
            return $event->addedPicUserIds === []
                && $event->removedPicUserIds === [(string) $this->picUser2->id];
        });

        // 2. Listener writes SESSION_UNASSIGNED row with url=null and sends FCM push carrying event_code
        $device = UserDevice::upsertForUser((string) $this->picUser2->id, 'android', 'tok-unassign-' . Str::random(8));
        $sentCalls = [];
        $this->app->instance(FcmClientInterface::class, new class($sentCalls) implements FcmClientInterface {
            public function __construct(public array &$calls) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls[] = compact('token', 'title', 'body', 'data', 'androidOptions');

                return FcmSendResult::ok('projects/gtd/messages/unassigned-1');
            }
        });

        $batchUlid = (string) Str::ulid();
        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($session, $batchUlid, [], [(string) $this->picUser2->id], (string) $this->superAdmin->id, 'new')
        );

        $notif = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UNASSIGNED')
            ->first();

        $this->assertNotNull($notif);
        $this->assertSame("SESSION_UNASSIGNED:{$session->id}:{$batchUlid}:{$this->picUser2->id}", $notif->dedupe_key);
        $this->assertSame('session_unassigned', $notif->data['type']);
        $this->assertSame('SESSION_UNASSIGNED', $notif->data['event_code']);
        $this->assertSame("Penugasan Anda pada sesi #{$session->assignment_no} telah dicabut.", $notif->data['title']);
        $this->assertArrayHasKey('url', $notif->data);
        $this->assertNull($notif->data['url']);

        // picUser1 was not removed or added -> no notification
        $this->assertSame(0, $this->picUser1->notifications()->where('shipping_session_id', $session->id)->count());

        // FCM payload carries event_code = SESSION_UNASSIGNED on the same single Android channel
        $this->assertCount(1, $sentCalls);
        $this->assertSame($device->push_id, $sentCalls[0]['token']);
        $this->assertSame('SESSION_UNASSIGNED', $sentCalls[0]['data']['event_code']);
        $this->assertSame((string) $session->id, $sentCalls[0]['data']['shipping_session_id']);
        $this->assertSame('gtd_shipping_updates', $sentCalls[0]['androidOptions']['channel_id']);
        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => (string) $notif->id,
            'user_device_id'  => (string) $device->id,
            'status'          => NotificationDelivery::STATUS_SENT,
        ]);

        // Mobile API inbox preserves url: null and event_code: SESSION_UNASSIGNED
        $this->actingAs($this->picUser2, 'sanctum')
            ->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.items.0.event_code', 'SESSION_UNASSIGNED')
            ->assertJsonPath('data.items.0.type', 'session_unassigned')
            ->assertJsonPath('data.items.0.url', null);
    }

    public function test_replace_pic_triggers_both_assigned_and_unassigned_while_resave_noop_triggers_nothing(): void
    {
        $session = $this->makeSession('RPL1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage->id,
            'user_id'               => $this->picUser1->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);

        // Re-save without change via assign-all -> dispatches nothing
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage->id => [(string) $this->picUser1->id],
                ],
            ])
            ->assertRedirect();
        Event::assertNotDispatched(SessionAssigned::class);

        // Dispatcher with empty added AND empty removed dispatches nothing
        app(SessionNotificationDispatcher::class)->dispatchAssigned($session, (string) Str::ulid(), [], [], (string) $this->superAdmin->id);
        Event::assertNotDispatched(SessionAssigned::class);

        // Replace picUser1 with picUser2 via assign-all -> added=[picUser2], removed=[picUser1]
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage->id => [(string) $this->picUser2->id],
                ],
            ])
            ->assertRedirect();

        $capturedEvent = null;
        Event::assertDispatched(SessionAssigned::class, function (SessionAssigned $event) use (&$capturedEvent): bool {
            $capturedEvent = $event;

            return $event->addedPicUserIds === [(string) $this->picUser2->id]
                && $event->removedPicUserIds === [(string) $this->picUser1->id];
        });

        $this->assertNotNull($capturedEvent);
        app(DispatchSessionNotifications::class)->handle($capturedEvent);

        // picUser2 receives SESSION_ASSIGNED; picUser1 receives SESSION_UNASSIGNED
        $this->assertSame(
            1,
            $this->picUser2->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_ASSIGNED')->count()
        );
        $this->assertSame(
            0,
            $this->picUser2->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UNASSIGNED')->count()
        );
        $this->assertSame(
            1,
            $this->picUser1->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_UNASSIGNED')->count()
        );
        $this->assertSame(
            0,
            $this->picUser1->notifications()->where('shipping_session_id', $session->id)->where('event_code', 'SESSION_ASSIGNED')->count()
        );
    }

    public function test_pure_removal_via_assign_all_dispatches_session_assigned_with_removed_only(): void
    {
        $session = $this->makeSession('REMALL1');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $stage = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage->id,
            'user_id'               => $this->picUser1->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage->id => [(string) $this->picUser1->id],
                ],
            ])
            ->assertRedirect();

        Event::assertDispatched(SessionAssigned::class, function (SessionAssigned $event) use ($stage): bool {
            return $event->addedPicUserIds === []
                && $event->removedPicUserIds === [(string) $this->picUser2->id]
                && $event->removedStagesByUser === [(string) $this->picUser2->id => [(string) $stage->id]];
        });
    }

    public function test_unassigned_from_stage1_while_still_holding_stage3_uses_per_stage_text(): void
    {
        $session = $this->makeSession('STG1V3');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp3 = Checkpoint::firstOrCreate(['sequence' => 3], ['name' => 'Pelabuhan']);

        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage1->id,
            'user_id'               => $this->picUser1->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage1->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => false,
        ]);

        // picUser2 ALSO holds stage 3 on the same session
        $stage3 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp3->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage3->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);

        $device = UserDevice::upsertForUser((string) $this->picUser2->id, 'android', 'tok-stg1v3-' . Str::random(8));
        $sentCalls = [];
        $this->app->instance(FcmClientInterface::class, new class($sentCalls) implements FcmClientInterface {
            public function __construct(public array &$calls) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls[] = compact('token', 'title', 'body', 'data', 'androidOptions');

                return FcmSendResult::ok('projects/gtd/messages/unassigned-stage');
            }
        });

        // Remove picUser2 from stage 1 only; picUser2 still holds stage 3
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage1->id}/assign", [
                'worker_ids' => [(string) $this->picUser1->id],
            ])
            ->assertRedirect();

        $notif = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UNASSIGNED')
            ->first();

        $expectedTitle = "Penugasan Anda pada Tahap 1 ({$cp1->name}) sesi #{$session->assignment_no} telah dicabut.";
        $this->assertNotNull($notif);
        $this->assertSame($expectedTitle, $notif->data['title']);
        $this->assertNull($notif->data['url']);
        $this->assertStringNotContainsString("pada sesi #{$session->assignment_no} telah dicabut", $notif->data['title']);

        // FCM push body also reflects stage-level copy (not session-wide revocation)
        $this->assertCount(1, $sentCalls);
        $this->assertSame($device->push_id, $sentCalls[0]['token']);
        $this->assertSame($expectedTitle, $sentCalls[0]['body']);
        $this->assertSame('SESSION_UNASSIGNED', $sentCalls[0]['data']['event_code']);

        // Verify English per-stage translation key
        $this->assertSame(
            "Your assignment on Stage 1 ({$cp1->name}) of session #{$session->assignment_no} has been revoked.",
            __('notifications.internal.session_unassigned_single_stage', [
                'sequence'      => 1,
                'stage_name'    => $cp1->name,
                'assignment_no' => $session->assignment_no,
            ], 'en')
        );
    }

    public function test_unassigned_from_multiple_stages_while_holding_another_uses_batch_summary_and_all_stages_uses_session_text(): void
    {
        $session = $this->makeSession('STGALL');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']);
        $cp3 = Checkpoint::firstOrCreate(['sequence' => 3], ['name' => 'Pelabuhan']);

        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        $stage3 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp3->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        foreach ([$stage1, $stage2, $stage3] as $st) {
            SessionCheckpointPic::create([
                'session_checkpoint_id' => $st->id,
                'user_id'               => $this->picUser2->id,
                'action_key'            => 'ALL',
                'is_primary'            => true,
            ]);
        }

        // 1. Revoke picUser2 from stage 1 AND stage 2 while keeping stage 3 -> multi-stage summary text
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage1->id => [(string) $this->picUser1->id],
                    (string) $stage2->id => [(string) $this->picUser1->id],
                    (string) $stage3->id => [(string) $this->picUser2->id],
                ],
            ])
            ->assertRedirect();

        $multiNotif = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UNASSIGNED')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($multiNotif);
        $this->assertSame(
            "Penugasan Anda pada 2 tahap (Tahap 1, 2) sesi #{$session->assignment_no} telah dicabut.",
            $multiNotif->data['title']
        );

        // Verify English multi-stage translation key
        $this->assertSame(
            "Your assignment on 2 stages (Tahap 1, 2) of session #{$session->assignment_no} has been revoked.",
            __('notifications.internal.session_unassigned_multi_stage', [
                'count'         => 2,
                'stage_summary' => 'Tahap 1, 2',
                'assignment_no' => $session->assignment_no,
            ], 'en')
        );

        // 2. Now revoke picUser2 from stage 3 as well (no stages left in session) -> session-level text
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/stages/{$stage3->id}/assign", [
                'worker_ids' => [(string) $this->picUser1->id],
            ])
            ->assertRedirect();

        $allNotifs = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UNASSIGNED')
            ->get();

        $this->assertCount(2, $allNotifs);
        $titles = $allNotifs->pluck('data.title')->all();
        $this->assertContains("Penugasan Anda pada sesi #{$session->assignment_no} telah dicabut.", $titles);
    }

    public function test_web_shared_props_and_internal_json_consistently_preserve_null_url_and_default_fallback(): void
    {
        $session = $this->makeSession('URLNULL');
        $writer = app(\App\Services\Notifications\NotificationWriterService::class);

        // 1. Explicit url => null (SESSION_UNASSIGNED)
        $resNull = $writer->writeOnce(
            recipient: $this->staffUser,
            eventCode: 'SESSION_UNASSIGNED',
            shippingSessionId: (string) $session->id,
            dedupeKey: "SESSION_UNASSIGNED:{$session->id}:webnull:{$this->staffUser->id}",
            data: [
                'type'          => 'session_unassigned',
                'event_code'    => 'SESSION_UNASSIGNED',
                'title'         => "Penugasan Anda pada sesi #{$session->assignment_no} telah dicabut.",
                'assignment_no' => $session->assignment_no,
                'url'           => null,
            ],
        );

        // 2. Missing url key (legacy fallback check)
        $resMissing = $writer->writeOnce(
            recipient: $this->staffUser,
            eventCode: 'SESSION_UPDATED',
            shippingSessionId: (string) $session->id,
            dedupeKey: "SESSION_UPDATED:{$session->id}:webmiss:{$this->staffUser->id}",
            data: [
                'type'          => 'session_updated',
                'event_code'    => 'SESSION_UPDATED',
                'title'         => 'Notifikasi tanpa kunci url',
                'assignment_no' => $session->assignment_no,
            ],
        );

        // Check Inertia shared props (HandleInertiaRequests)
        $inertiaMiddleware = app(\App\Http\Middleware\HandleInertiaRequests::class);
        $request = \Illuminate\Http\Request::create('/dashboard', 'GET');
        $request->setUserResolver(fn () => $this->staffUser->fresh());
        $shared = $inertiaMiddleware->share($request);

        $sharedById = collect($shared['notifications']['latest'])->keyBy('id');
        $this->assertArrayHasKey('url', $sharedById[$resNull['notification_id']]);
        $this->assertNull($sharedById[$resNull['notification_id']]['url']);
        $this->assertSame('/monitoring-checkpoint', $sharedById[$resMissing['notification_id']]['url']);

        // Check Internal\NotificationController JSON endpoint (GET /notifications)
        $jsonResp = $this->actingAs($this->staffUser)
            ->getJson('/notifications')
            ->assertOk();

        $jsonById = collect($jsonResp->json('notifications'))->keyBy('id');
        $this->assertArrayHasKey('url', $jsonById[$resNull['notification_id']]);
        $this->assertNull($jsonById[$resNull['notification_id']]['url']);
        $this->assertSame('/monitoring-checkpoint', $jsonById[$resMissing['notification_id']]['url']);
    }

    public function test_assign_all_batch_moving_pic_from_stage1_to_stage2_notifies_both_stage1_unassigned_and_stage2_assigned(): void
    {
        $session = $this->makeSession('MOVE12');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']);

        // Initially: picUser2 (PIC X) holds Stage 1 ONLY; picUser1 holds Stage 2
        $stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->picUser2->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage1->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);

        $stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser1->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage2->id,
            'user_id'               => $this->picUser1->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);

        // In ONE assignAllStages batch: remove picUser2 from Stage 1 and add picUser2 to Stage 2
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage1->id => [(string) $this->picUser1->id],
                    (string) $stage2->id => [(string) $this->picUser2->id],
                ],
            ])
            ->assertRedirect();

        $assignedNotifs = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_ASSIGNED')
            ->get();
        $unassignedNotifs = $this->picUser2->notifications()
            ->where('shipping_session_id', $session->id)
            ->where('event_code', 'SESSION_UNASSIGNED')
            ->get();

        $this->assertCount(1, $assignedNotifs, 'PIC X must receive SESSION_ASSIGNED for Stage 2');
        $this->assertSame(
            "Anda ditugaskan pada Tahap 2 ({$cp2->name}) untuk sesi {$session->assignment_no}.",
            $assignedNotifs->first()->data['title']
        );

        $this->assertCount(1, $unassignedNotifs, 'PIC X must ALSO receive per-stage SESSION_UNASSIGNED for Stage 1');
        $this->assertSame(
            "Penugasan Anda pada Tahap 1 ({$cp1->name}) sesi #{$session->assignment_no} telah dicabut.",
            $unassignedNotifs->first()->data['title']
        );
        $this->assertNull($unassignedNotifs->first()->data['url']);

        // Distinct dedupe keys for assigned vs unassigned within the same batch
        $this->assertStringStartsWith("SESSION_ASSIGNED:{$session->id}:", (string) $assignedNotifs->first()->dedupe_key);
        $this->assertStringStartsWith("SESSION_UNASSIGNED:{$session->id}:", (string) $unassignedNotifs->first()->dedupe_key);

        // Re-saving unchanged after the move must NOT dispatch anything
        Event::fake([SessionAssigned::class]);
        $this->actingAs($this->superAdmin)
            ->post("/sesi-pekerja/{$session->id}/assign-all", [
                'assignments' => [
                    (string) $stage1->id => [(string) $this->picUser1->id],
                    (string) $stage2->id => [(string) $this->picUser2->id],
                ],
            ])
            ->assertRedirect();
        Event::assertNotDispatched(SessionAssigned::class);
    }

    public function test_same_stage_remove_and_add_noop_is_excluded_while_cross_stage_is_deduped_per_batch(): void
    {
        $session = $this->makeSession('NOOPSTG');
        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']);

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
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $stage2->id,
            'user_id'               => $this->picUser2->id,
            'action_key'            => 'ALL',
            'is_primary'            => true,
        ]);

        // 1. Same stage in both addedStagesByUser and removedStagesByUser -> no-op, 0 notifications
        $sameStageEvent = new SessionAssigned(
            session: $session,
            batchUlid: (string) Str::ulid(),
            addedPicUserIds: [(string) $this->picUser2->id],
            removedPicUserIds: [(string) $this->picUser2->id],
            actorId: (string) $this->superAdmin->id,
            pipelineMode: 'new',
            removedStagesByUser: [(string) $this->picUser2->id => [(string) $stage2->id]],
            addedStagesByUser: [(string) $this->picUser2->id => [(string) $stage2->id]],
        );

        app(DispatchSessionNotifications::class)->handle($sameStageEvent);
        $this->assertSame(0, $this->picUser2->notifications()->where('shipping_session_id', $session->id)->count());

        // 2. Cross-stage move replayed twice with same batchUlid -> dedupe keeps exactly 1 assigned + 1 unassigned
        $batchUlid = (string) Str::ulid();
        $crossStageEvent = new SessionAssigned(
            session: $session,
            batchUlid: $batchUlid,
            addedPicUserIds: [(string) $this->picUser2->id],
            removedPicUserIds: [(string) $this->picUser2->id],
            actorId: (string) $this->superAdmin->id,
            pipelineMode: 'new',
            removedStagesByUser: [(string) $this->picUser2->id => [(string) $stage1->id]],
            addedStagesByUser: [(string) $this->picUser2->id => [(string) $stage2->id]],
        );

        $listener = app(DispatchSessionNotifications::class);
        $listener->handle($crossStageEvent);
        $listener->handle($crossStageEvent);

        $this->assertSame(
            1,
            $this->picUser2->notifications()
                ->where('dedupe_key', "SESSION_ASSIGNED:{$session->id}:{$batchUlid}:{$this->picUser2->id}")
                ->count()
        );
        $this->assertSame(
            1,
            $this->picUser2->notifications()
                ->where('dedupe_key', "SESSION_UNASSIGNED:{$session->id}:{$batchUlid}:{$this->picUser2->id}")
                ->count()
        );
    }
}

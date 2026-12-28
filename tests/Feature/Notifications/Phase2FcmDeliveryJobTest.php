<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Events\ShippingSession\SessionAssigned;
use App\Events\ShippingSession\SessionCompleted;
use App\Events\ShippingSession\SessionUpdated;
use App\Jobs\SendFcmNotificationJob;
use App\Listeners\DispatchSessionNotifications;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\NotificationDelivery;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Notifications\Contracts\FcmClientInterface;
use App\Services\Notifications\FcmSendResult;
use App\Services\Notifications\NotificationWriterService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase2FcmDeliveryJobTest extends TestCase
{
    use DatabaseTransactions;

    private User $picUser;
    private User $adminUser;
    private ShippingSession $session;
    private SessionCheckpoint $stage1;
    private SessionCheckpoint $stage2;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'notifications.pipeline'         => 'new',
            'notifications.fcm_enabled'      => true,
            'notifications.queue_connection' => 'sync',
        ]);

        Role::firstOrCreate(['name' => UserRole::SuperAdmin->value, 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => UserRole::FieldWorker->value, 'guard_name' => 'web']);

        $sfx = Str::lower(Str::random(6));
        $customer = Customer::create([
            'company_name' => "PT FCM {$sfx}",
            'pic_name'     => 'PIC',
            'email'        => "fcm_{$sfx}@example.com",
            'phone'        => '0812',
        ]);

        $this->adminUser = User::create([
            'name'              => 'Admin',
            'email'             => "adm_{$sfx}@example.com",
            'password'          => bcrypt('Secret123!'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->adminUser->assignRole(UserRole::SuperAdmin->value);

        $this->picUser = User::create([
            'name'              => 'PIC Worker',
            'email'             => "pic_{$sfx}@example.com",
            'password'          => bcrypt('Secret123!'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->picUser->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $customer->id,
            'created_by'     => $this->adminUser->id,
            'assignment_no'  => "LTR-FCM-{$sfx}",
            'cargo_name'     => 'Bulldozer',
            'total_quantity' => 1,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $cp1 = Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Step 1']);
        $cp2 = Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Step 2']);
        $this->stage1 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $cp1->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
        ]);
        $this->stage2 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $cp2->id,
            'pic_user_id'         => $this->picUser->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
    }

    public function test_fcm_payload_uses_android_channel_priority_tag_and_string_data(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-payload-' . Str::random(8));

        $sentCalls = [];
        $this->app->instance(FcmClientInterface::class, new class($sentCalls) implements FcmClientInterface {
            public function __construct(public array &$calls) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->calls[] = compact('token', 'title', 'body', 'data', 'androidOptions');

                return FcmSendResult::ok('projects/gtd/messages/123');
            }
        });

        app(DispatchSessionNotifications::class)->handle(
            new SessionUpdated($this->session, $this->stage1, $this->stage2, (string) $this->adminUser->id, 'new')
        );

        $this->assertCount(1, $sentCalls);
        $call = $sentCalls[0];
        $this->assertSame($device->push_id, $call['token']);
        $this->assertSame('gtd_shipping_updates', $call['androidOptions']['channel_id']);
        $this->assertSame('high', $call['androidOptions']['priority']);
        $this->assertSame('session_updated:' . strtolower((string) $this->session->id), $call['androidOptions']['tag']);
        $this->assertSame('session_updated_' . strtolower((string) $this->session->id), $call['androidOptions']['collapse_key']);

        foreach ($call['data'] as $key => $val) {
            $this->assertIsString($val, "FCM data value for '{$key}' must be string");
        }
        $this->assertSame((string) $this->session->id, $call['data']['shipping_session_id']);
        $this->assertSame((string) $this->stage2->id, $call['data']['session_checkpoint_id']);
        $this->assertSame('2', $call['data']['checkpoint_sequence']);

        $this->assertDatabaseHas('notification_deliveries', [
            'user_device_id'      => (string) $device->id,
            'status'              => NotificationDelivery::STATUS_SENT,
            'provider_message_id' => 'projects/gtd/messages/123',
        ]);
    }

    public function test_listener_retry_after_writer_commit_sends_push_exactly_once(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-retry-' . Str::random(8));
        $batchUlid = (string) Str::ulid();

        // Simulate crash AFTER writer committed notification + pending delivery, BEFORE job was dispatched
        $writer = app(NotificationWriterService::class);
        $writeRes = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_ASSIGNED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "SESSION_ASSIGNED:{$this->session->id}:{$batchUlid}:{$this->picUser->id}",
            data: [
                'type'                  => 'session_assigned',
                'event_code'            => 'SESSION_ASSIGNED',
                'title'                 => 'Assigned',
                'shipping_session_id'   => (string) $this->session->id,
                'session_checkpoint_id' => null,
                'checkpoint_sequence'   => null,
                'assignment_no'         => $this->session->assignment_no,
                'url'                   => "/sesi-pekerja/{$this->session->id}",
            ],
        );
        $this->assertTrue($writeRes['inserted']);
        $this->assertSame(1, $writeRes['deliveries_created']);

        $sentCount = 0;
        $this->app->instance(FcmClientInterface::class, new class($sentCount) implements FcmClientInterface {
            public function __construct(public int &$count) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->count++;

                return FcmSendResult::ok('projects/gtd/messages/retry-ok');
            }
        });

        // Listener retries with same event -> writer hits dedupe_key conflict (inserted=false),
        // yet pending delivery is still dispatched and sent once
        $event = new SessionAssigned($this->session, $batchUlid, [(string) $this->picUser->id], [], (string) $this->adminUser->id, 'new');
        app(DispatchSessionNotifications::class)->handle($event);

        // Second retry must NOT send again (atomic claim sees status=sent)
        app(DispatchSessionNotifications::class)->handle($event);

        $this->assertSame(1, $sentCount);
        $this->assertDatabaseHas('notification_deliveries', [
            'notification_id' => $writeRes['notification_id'],
            'user_device_id'  => (string) $device->id,
            'status'          => NotificationDelivery::STATUS_SENT,
            'attempts'        => 1,
        ]);
    }

    public function test_batch_assigned_deep_links_to_session_only_without_checkpoint_id(): void
    {
        // Multi-stage assignment: PIC holds both stage1 and stage2
        $this->stage1->update(['pic_user_id' => $this->picUser->id]);

        $batchUlid = (string) Str::ulid();
        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($this->session, $batchUlid, [(string) $this->picUser->id], [], (string) $this->adminUser->id, 'new')
        );

        $notif = $this->picUser->notifications()->where('shipping_session_id', $this->session->id)->where('event_code', 'SESSION_ASSIGNED')->first();
        $this->assertNotNull($notif);
        $this->assertSame((string) $this->session->id, $notif->data['shipping_session_id']);
        $this->assertNull($notif->data['session_checkpoint_id']);
        $this->assertNull($notif->data['checkpoint_sequence']);
        $this->assertSame(2, $notif->data['stage_count']);
        $this->assertStringContainsString('2 tahap', (string) $notif->data['title']);
    }

    public function test_single_stage_assigned_includes_checkpoint_id_sequence_and_stage_name(): void
    {
        // Single-stage assignment: in setUp(), picUser is assigned only to stage2
        $batchUlid = (string) Str::ulid();
        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($this->session, $batchUlid, [(string) $this->picUser->id], [], (string) $this->adminUser->id, 'new')
        );

        $notif = $this->picUser->notifications()->where('shipping_session_id', $this->session->id)->where('event_code', 'SESSION_ASSIGNED')->first();
        $this->assertNotNull($notif);
        $this->assertSame((string) $this->stage2->id, $notif->data['session_checkpoint_id']);
        $this->assertSame(2, $notif->data['checkpoint_sequence']);
        $this->assertStringContainsString('Tahap 2', (string) $notif->data['title']);
    }

    public function test_permanent_invalid_token_marks_failed_and_deactivates_device_without_rethrow(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-invalid-' . Str::random(8));

        $this->app->instance(FcmClientInterface::class, new class implements FcmClientInterface {
            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                return FcmSendResult::permanentInvalidToken('Requested entity was not found (UNREGISTERED)');
            }
        });

        app(DispatchSessionNotifications::class)->handle(
            new SessionAssigned($this->session, (string) Str::ulid(), [(string) $this->picUser->id], [], (string) $this->adminUser->id, 'new')
        );

        $this->assertDatabaseHas('notification_deliveries', [
            'user_device_id' => (string) $device->id,
            'status'         => NotificationDelivery::STATUS_FAILED,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'id'        => (string) $device->id,
            'is_active' => false,
        ]);
    }

    public function test_transient_error_rethrows_for_backoff_and_failed_marks_delivery_failed(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-trans-' . Str::random(8));
        $writer = app(NotificationWriterService::class);
        $res = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_COMPLETED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:TRANS:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Done', 'assignment_no' => $this->session->assignment_no],
        );

        $delivery = NotificationDelivery::where('notification_id', $res['notification_id'])->firstOrFail();

        $failingClient = new class implements FcmClientInterface {
            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                throw new \RuntimeException('FCM 503 Unavailable');
            }
        };

        $job = new SendFcmNotificationJob((string) $delivery->id);
        $this->assertSame([10, 60, 300], $job->backoff());

        $threw = false;
        try {
            $job->handle($failingClient);
        } catch (\RuntimeException $e) {
            $threw = true;
            $this->assertSame('FCM 503 Unavailable', $e->getMessage());
        }

        $this->assertTrue($threw, 'Transient error must be rethrown so Laravel retry/backoff applies');
        $this->assertDatabaseHas('notification_deliveries', [
            'id'       => (string) $delivery->id,
            'status'   => NotificationDelivery::STATUS_PENDING,
            'attempts' => 1,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'id'        => (string) $device->id,
            'is_active' => true,
        ]);

        // After exhausting retries, failed() marks delivery failed
        $job->failed(new \RuntimeException('FCM 503 Unavailable'));
        $this->assertDatabaseHas('notification_deliveries', [
            'id'     => (string) $delivery->id,
            'status' => NotificationDelivery::STATUS_FAILED,
        ]);
    }

    public function test_expired_delivery_past_ttl_is_marked_expired_without_calling_fcm(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-ttl-' . Str::random(8));
        $writer = app(NotificationWriterService::class);
        $res = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_COMPLETED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:EXPIRED:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Old', 'assignment_no' => $this->session->assignment_no],
        );

        $delivery = NotificationDelivery::where('notification_id', $res['notification_id'])->firstOrFail();
        DB::table('notification_deliveries')->where('id', $delivery->id)->update(['created_at' => now()->subHours(30)]);

        $called = false;
        $client = new class($called) implements FcmClientInterface {
            public function __construct(public bool &$called) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->called = true;

                return FcmSendResult::ok('should-not-send');
            }
        };

        (new SendFcmNotificationJob((string) $delivery->id))->handle($client);

        $this->assertFalse($called);
        $this->assertDatabaseHas('notification_deliveries', [
            'id'             => (string) $delivery->id,
            'user_device_id' => (string) $device->id,
            'status'         => NotificationDelivery::STATUS_EXPIRED,
        ]);
    }

    public function test_invalid_payload_and_sender_mismatch_mark_failed_without_deactivating_device(): void
    {
        // Verify helper distinguishes dead token vs malformed payload
        $this->assertTrue(\App\Services\Notifications\KreaitFcmClient::isInvalidRegistrationTokenMessage('The registration token is not a valid FCM registration token'));
        $this->assertFalse(\App\Services\Notifications\KreaitFcmClient::isInvalidRegistrationTokenMessage('Invalid JSON payload received. Unknown name "bad_field"'));

        $device1 = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-payload-err-' . Str::random(8));
        $writer = app(NotificationWriterService::class);

        $res1 = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_COMPLETED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:BADPAYLOAD:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Payload test', 'assignment_no' => $this->session->assignment_no],
        );
        $delivery1 = NotificationDelivery::where('notification_id', $res1['notification_id'])->firstOrFail();

        $invalidPayloadClient = new class implements FcmClientInterface {
            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                return FcmSendResult::permanentNonTokenFailure('Invalid JSON payload received', 'INVALID_ARGUMENT');
            }
        };

        (new SendFcmNotificationJob((string) $delivery1->id))->handle($invalidPayloadClient);

        $this->assertDatabaseHas('notification_deliveries', [
            'id'     => (string) $delivery1->id,
            'status' => NotificationDelivery::STATUS_FAILED,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'id'        => (string) $device1->id,
            'is_active' => true,
        ]);

        // Sender ID mismatch must also NOT deactivate device
        $res2 = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_COMPLETED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:SENDERMISMATCH:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Sender mismatch test', 'assignment_no' => $this->session->assignment_no],
        );
        $delivery2 = NotificationDelivery::where('notification_id', $res2['notification_id'])->firstOrFail();

        $senderMismatchClient = new class implements FcmClientInterface {
            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                return FcmSendResult::permanentNonTokenFailure('SenderId mismatch', 'SENDER_ID_MISMATCH');
            }
        };

        (new SendFcmNotificationJob((string) $delivery2->id))->handle($senderMismatchClient);

        $this->assertDatabaseHas('notification_deliveries', [
            'id'     => (string) $delivery2->id,
            'status' => NotificationDelivery::STATUS_FAILED,
        ]);
        $this->assertDatabaseHas('user_devices', [
            'id'        => (string) $device1->id,
            'is_active' => true,
        ]);
    }

    public function test_non_fcm_token_push_id_type_is_skipped_without_calling_fcm(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'fid-value-' . Str::random(8), 'fid');
        $writer = app(NotificationWriterService::class);
        $res = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_ASSIGNED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:FIDSKIP:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'FID skip', 'assignment_no' => $this->session->assignment_no],
        );

        $delivery = NotificationDelivery::where('notification_id', $res['notification_id'])->firstOrFail();

        $called = false;
        $client = new class($called) implements FcmClientInterface {
            public function __construct(public bool &$called) {}

            public function send(string $token, string $title, string $body, array $data, array $androidOptions): FcmSendResult
            {
                $this->called = true;

                return FcmSendResult::ok('should-not-send');
            }
        };

        (new SendFcmNotificationJob((string) $delivery->id))->handle($client);

        $this->assertFalse($called);
        $delivery->refresh();
        $this->assertSame(NotificationDelivery::STATUS_SKIPPED, $delivery->status);
        $this->assertStringContainsString("Unsupported push_id_type 'fid'", (string) $delivery->error_message);
        $this->assertDatabaseHas('user_devices', ['id' => (string) $device->id, 'is_active' => true]);
    }

    public function test_sweep_stale_processing_requeues_within_ttl_and_fails_past_ttl(): void
    {
        $device = UserDevice::upsertForUser((string) $this->picUser->id, 'android', 'tok-sweep-' . Str::random(8));
        $writer = app(NotificationWriterService::class);

        $resWithinTtl = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_UPDATED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:SWEEP1:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Stuck fresh', 'assignment_no' => $this->session->assignment_no],
        );
        $resPastTtl = $writer->writeOnce(
            recipient: $this->picUser,
            eventCode: 'SESSION_UPDATED',
            shippingSessionId: (string) $this->session->id,
            dedupeKey: "P2:SWEEP2:{$this->session->id}:{$this->picUser->id}",
            data: ['title' => 'Stuck old', 'assignment_no' => $this->session->assignment_no],
        );

        $dFresh = NotificationDelivery::where('notification_id', $resWithinTtl['notification_id'])->firstOrFail();
        $dOld = NotificationDelivery::where('notification_id', $resPastTtl['notification_id'])->firstOrFail();

        // Mark both stuck in processing (> 10 minutes ago)
        DB::table('notification_deliveries')->where('id', $dFresh->id)->update([
            'status'     => NotificationDelivery::STATUS_PROCESSING,
            'created_at' => now()->subMinutes(20),
            'updated_at' => now()->subMinutes(15),
        ]);
        DB::table('notification_deliveries')->where('id', $dOld->id)->update([
            'status'     => NotificationDelivery::STATUS_PROCESSING,
            'created_at' => now()->subHours(30),
            'updated_at' => now()->subMinutes(15),
        ]);

        $this->artisan('notifications:sweep-stale-deliveries', ['--minutes' => 10])
            ->assertSuccessful();

        $this->assertDatabaseHas('notification_deliveries', [
            'id'             => (string) $dFresh->id,
            'user_device_id' => (string) $device->id,
            'status'         => NotificationDelivery::STATUS_PENDING,
        ]);
        $this->assertDatabaseHas('notification_deliveries', [
            'id'             => (string) $dOld->id,
            'user_device_id' => (string) $device->id,
            'status'         => NotificationDelivery::STATUS_FAILED,
            'error_message'  => 'stale_processing',
        ]);
    }
}

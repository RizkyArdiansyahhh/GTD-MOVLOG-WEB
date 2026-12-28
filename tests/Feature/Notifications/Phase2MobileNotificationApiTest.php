<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\ShippingSession;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Notifications\NotificationWriterService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Phase2MobileNotificationApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $worker1;
    private User $worker2;
    private ShippingSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => UserRole::FieldWorker->value, 'guard_name' => 'web']);
        $sfx = Str::lower(Str::random(6));

        $customer = Customer::create([
            'company_name' => "PT API {$sfx}",
            'pic_name'     => 'PIC',
            'email'        => "cust_{$sfx}@example.com",
            'phone'        => '0811',
        ]);

        $this->worker1 = User::create([
            'name'              => 'Worker One',
            'email'             => "w1_{$sfx}@example.com",
            'password'          => bcrypt('Secret123!'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->worker1->assignRole(UserRole::FieldWorker->value);

        $this->worker2 = User::create([
            'name'              => 'Worker Two',
            'email'             => "w2_{$sfx}@example.com",
            'password'          => bcrypt('Secret123!'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->worker2->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $customer->id,
            'created_by'     => $this->worker1->id,
            'assignment_no'  => "LTR-P2-{$sfx}",
            'cargo_name'     => 'Excavator',
            'total_quantity' => 2,
            'unit'           => 'Unit',
            'origin'         => 'Jakarta',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);
    }

    public function test_testing_environment_forces_legacy_pipeline_and_fcm_disabled(): void
    {
        $this->assertSame('legacy', config('notifications.pipeline'));
        $this->assertFalse(config('notifications.fcm_enabled'));
    }

    public function test_cursor_pagination_unread_filter_and_mark_read_lifecycle(): void
    {
        $writer = app(NotificationWriterService::class);
        $ids = [];
        for ($i = 1; $i <= 3; $i++) {
            $res = $writer->writeOnce(
                recipient: $this->worker1,
                eventCode: 'SESSION_UPDATED',
                shippingSessionId: (string) $this->session->id,
                dedupeKey: "P2:PAG:{$this->session->id}:{$i}:{$this->worker1->id}",
                data: [
                    'type'                  => 'session_updated',
                    'event_code'            => 'SESSION_UPDATED',
                    'title'                 => "Notif #{$i}",
                    'shipping_session_id'   => (string) $this->session->id,
                    'session_checkpoint_id' => "cp-{$i}",
                    'checkpoint_sequence'   => $i,
                    'assignment_no'         => $this->session->assignment_no,
                    'url'                   => '/monitoring-checkpoint/' . rawurlencode($this->session->assignment_no),
                ],
            );
            $ids[] = $res['notification_id'];
            DB::table('notifications')
                ->where('id', $res['notification_id'])
                ->update(['created_at' => now()->subMinutes(10 - $i)]);
        }

        // Page 1 (limit=2)
        $page1 = $this->actingAs($this->worker1, 'sanctum')
            ->getJson('/api/v1/notifications?limit=2')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.unread_count', 3)
            ->assertJsonPath('data.has_more', true)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.shipping_session_id', (string) $this->session->id)
            ->assertJsonPath('data.items.0.session_checkpoint_id', 'cp-3')
            ->assertJsonPath('data.items.0.checkpoint_sequence', 3);

        $cursor = $page1->json('data.next_cursor');
        $this->assertNotEmpty($cursor);

        // Page 2 using next_cursor
        $page2 = $this->actingAs($this->worker1, 'sanctum')
            ->getJson('/api/v1/notifications?limit=2&cursor=' . urlencode($cursor))
            ->assertOk()
            ->assertJsonPath('data.has_more', false)
            ->assertJsonCount(1, 'data.items');

        $allReturnedIds = array_merge(
            array_column($page1->json('data.items'), 'id'),
            array_column($page2->json('data.items'), 'id'),
        );
        $this->assertCount(3, array_unique($allReturnedIds));

        // Unread count endpoint
        $this->actingAs($this->worker1, 'sanctum')
            ->getJson('/api/v1/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 3);

        // Mark single notification as read
        $this->actingAs($this->worker1, 'sanctum')
            ->postJson("/api/v1/notifications/{$ids[0]}/read")
            ->assertOk()
            ->assertJsonPath('data.unread_count', 2);

        // Other user cannot mark worker1's notification as read
        $this->actingAs($this->worker2, 'sanctum')
            ->postJson("/api/v1/notifications/{$ids[1]}/read")
            ->assertStatus(404);

        // unread_only filter returns only 2 unread items
        $this->actingAs($this->worker1, 'sanctum')
            ->getJson('/api/v1/notifications?unread_only=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.items');

        // Mark all as read
        $this->actingAs($this->worker1, 'sanctum')
            ->postJson('/api/v1/notifications/read-all')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
    }

    public function test_device_upsert_reassignment_and_revoke_on_logout(): void
    {
        $pushId = 'fcm-device-' . Str::random(16);

        // Worker 1 registers device
        $this->actingAs($this->worker1, 'sanctum')
            ->postJson('/api/v1/devices', [
                'push_id'     => $pushId,
                'platform'    => 'android',
                'device_name' => 'Galaxy A54',
            ])
            ->assertOk()
            ->assertJsonPath('data.platform', 'android')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('user_devices', [
            'push_id'   => $pushId,
            'user_id'   => (string) $this->worker1->id,
            'is_active' => true,
        ]);

        // Worker 2 logs in on the SAME device -> user_id moves to worker2
        $this->actingAs($this->worker2, 'sanctum')
            ->postJson('/api/v1/devices', [
                'push_id'     => $pushId,
                'platform'    => 'android',
                'device_name' => 'Galaxy A54',
            ])
            ->assertOk();

        $this->assertSame(1, UserDevice::where('push_id', $pushId)->count());
        $this->assertDatabaseHas('user_devices', [
            'push_id'   => $pushId,
            'user_id'   => (string) $this->worker2->id,
            'is_active' => true,
        ]);

        // Worker 1 attempting DELETE on device now owned by worker2 does NOT revoke it
        $this->actingAs($this->worker1, 'sanctum')
            ->deleteJson('/api/v1/devices', ['push_id' => $pushId])
            ->assertOk()
            ->assertJsonPath('data.revoked', false);

        $this->assertDatabaseHas('user_devices', [
            'push_id'   => $pushId,
            'user_id'   => (string) $this->worker2->id,
            'is_active' => true,
        ]);

        // Worker 1 logging out with worker2's push_id must NOT deactivate worker2's device
        $this->app['auth']->forgetGuards();
        $worker1Token = $this->worker1->createToken('flutter-app')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$worker1Token}")
            ->postJson('/api/v1/auth/logout', ['push_id' => $pushId])
            ->assertOk();

        $this->assertDatabaseHas('user_devices', [
            'push_id'   => $pushId,
            'user_id'   => (string) $this->worker2->id,
            'is_active' => true,
        ]);

        // Worker 2 logs out with push_id -> token revoked & device deactivated
        $this->app['auth']->forgetGuards();
        $token = $this->worker2->createToken('flutter-app')->plainTextToken;
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/v1/auth/logout', ['push_id' => $pushId])
            ->assertOk();

        $this->assertDatabaseHas('user_devices', [
            'push_id'   => $pushId,
            'user_id'   => (string) $this->worker2->id,
            'is_active' => false,
        ]);
    }

    public function test_register_device_validation_rejects_invalid_payloads(): void
    {
        $this->actingAs($this->worker1, 'sanctum')
            ->postJson('/api/v1/devices', [
                'push_id'      => '',
                'platform'     => 'windows_phone',
                'push_id_type' => 'apns_legacy',
                'device_name'  => str_repeat('A', 130),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['push_id', 'platform', 'push_id_type', 'device_name']);
    }
}

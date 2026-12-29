<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\PbmTrip;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PbmTripTest extends TestCase
{
    use RefreshDatabase;

    private User $pic;
    private ShippingSession $session;
    private SessionCheckpoint $step1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->pic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->pic->assignRole(UserRole::FieldWorker->value);

        $customer = Customer::create([
            'company_name' => 'PT Test PBM',
            'address'      => 'Jakarta',
        ]);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();

        $this->session = ShippingSession::create([
            'customer_id'           => $customer->id,
            'created_by'            => $this->pic->id,
            'assignment_no'         => 'TRK-PBM-TEST-01',
            'cargo_name'            => 'Excavator CAT 320',
            'total_quantity'        => 1,
            'unit'                  => 'Unit',
            'origin'                => 'Jakarta',
            'destination'           => 'Balikpapan',
            'current_checkpoint_id' => $cp1->id,
            'status'                => 'in_transit',
        ]);

        $this->step1 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $cp1->id,
            'pic_user_id'         => $this->pic->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS->value,
        ]);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $this->pic->id,
            'responsibility_scope'  => 'ALL',
            'is_primary'            => true,
        ]);
    }

    public function test_pbm_trip_requires_ciqp_cleared_gate(): void
    {
        Sanctum::actingAs($this->pic);

        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips", [
            'client_event_id' => 'pbm-ciqp-block-1',
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'CIQP_NOT_CLEARED');
    }

    public function test_multiple_pbm_trips_and_milestones_save_actor_gps_and_void(): void
    {
        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'status'                => 'CLEARED',
            'cleared_at'            => now(),
            'created_by'            => $this->pic->id,
        ]);

        Sanctum::actingAs($this->pic);

        // Create Trip #1 (idempotent replay check)
        $res1 = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips", [
            'client_event_id' => 'trip-1-create',
        ])->assertStatus(201);

        $trip1Id = $res1->json('data.id');
        $this->assertSame(1, $res1->json('data.trip_no'));
        $this->assertSame('in_progress', $res1->json('data.status'));

        // Cannot create Trip #2 while Trip #1 is still in_progress
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips", [
            'client_event_id' => 'trip-2-blocked',
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'PBM_TRIP_IN_PROGRESS');

        // Record departed, arrived, onboard on Trip #1
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips/{$trip1Id}/milestone", [
            'milestone' => 'departed',
            'latitude'  => -6.101,
            'longitude' => 106.881,
            'event_at'  => '2026-12-19T08:00:00Z',
        ])->assertOk()
            ->assertJsonPath('data.departed_by', (string) $this->pic->id)
            ->assertJsonPath('data.status', 'in_progress');

        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips/{$trip1Id}/milestone", [
            'milestone' => 'arrived',
            'latitude'  => -6.111,
            'longitude' => 106.891,
        ])->assertOk()
            ->assertJsonPath('data.arrived_by', (string) $this->pic->id);

        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips/{$trip1Id}/milestone", [
            'milestone' => 'onboard',
            'latitude'  => -6.112,
            'longitude' => 106.892,
        ])->assertOk()
            ->assertJsonPath('data.onboard_by', (string) $this->pic->id)
            ->assertJsonPath('data.status', 'completed');

        // Create Trip #2 and void it
        $res2 = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips", [
            'client_event_id' => 'trip-2-create',
        ])->assertStatus(201);

        $trip2Id = $res2->json('data.id');
        $this->assertSame(2, $res2->json('data.trip_no'));

        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips/{$trip2Id}/void", [
            'reason' => 'Cuaca buruk, perahu kembali ke darat',
        ])->assertOk()
            ->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.voided_by', (string) $this->pic->id);

        // Recording milestone on voided trip rejected
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips/{$trip2Id}/milestone", [
            'milestone' => 'departed',
            'latitude'  => -6.1,
            'longitude' => 106.8,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'PBM_TRIP_VOIDED');

        $this->assertSame(2, PbmTrip::where('session_checkpoint_id', $this->step1->id)->count());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\CiqpAgencyClearance;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CiqpAgencyClearanceTest extends TestCase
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
            'company_name' => 'PT Test CIQP',
            'address'      => 'Jakarta',
        ]);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();

        $this->session = ShippingSession::create([
            'customer_id'           => $customer->id,
            'created_by'            => $this->pic->id,
            'assignment_no'         => 'TRK-CIQP-TEST-01',
            'cargo_name'            => 'Excavator CAT 320',
            'total_quantity'        => 1,
            'unit'                  => 'Unit',
            'origin'                => 'Jakarta',
            'destination'           => 'Balikpapan',
            'current_checkpoint_id' => $cp1->id,
            'status'                => 'in_transit',
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->pic->id,
        ]);

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->where('checkpoint_id', $cp1->id)
            ->firstOrFail();

        $this->step1->update(['status' => SessionCheckpointStatus::IN_PROGRESS->value]);
    }

    public function test_partial_agency_clear_keeps_in_progress_and_blocks_pbm_until_all_required_cleared(): void
    {
        Sanctum::actingAs($this->pic);

        $report = app(MovementService::class)->getOrCreateGeneralReport(
            $this->session,
            $this->step1,
            $this->pic->id
        );
        $photo = ReportPhoto::create([
            'report_id'       => $report->id,
            'field_key'       => 'foto_ciqp_approval',
            'action_key'      => 'ciqp',
            'client_event_id' => 'evt-ciqp-proof-1',
            'photo_url'       => 'https://example.test/storage/ciqp-proof.jpg',
            'taken_at'        => now(),
        ]);

        // Clearing without photo must fail validation
        $noPhoto = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'BEA_CUKAI', 'is_required' => true, 'status' => 'CLEARED'],
                    ],
                ],
            ]
        );
        $noPhoto->assertStatus(422);
        $noPhoto->assertJsonPath('error_code', 'CIQP_CLEARED_PHOTO_REQUIRED');

        // 1. Bea Cukai CLEARED (with photo), Imigrasi N/A, Karantina IN_PROGRESS, Syahbandar PENDING
        $res = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'waktu_mulai_ciqp' => now()->toIso8601String(),
                    'ciqp_agencies' => [
                        ['agency_code' => 'BEA_CUKAI', 'is_required' => true, 'status' => 'CLEARED', 'document_number' => 'BC-01', 'photo_ids' => [$photo->id]],
                        ['agency_code' => 'IMIGRASI', 'is_required' => false, 'status' => 'PENDING'],
                        ['agency_code' => 'KARANTINA', 'is_required' => true, 'status' => 'IN_PROGRESS'],
                        ['agency_code' => 'SYAHBANDAR', 'is_required' => true, 'status' => 'PENDING'],
                    ],
                ],
            ]
        );
        $res->assertStatus(201);
        $res->assertJsonPath('data.ciqp_record.status', 'IN_PROGRESS');
        $res->assertJsonPath('data.ciqp_record.required_count', 3);
        $res->assertJsonPath('data.ciqp_record.cleared_count', 1);

        // PBM trip still blocked
        $pbmBlocked = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips"
        );
        $pbmBlocked->assertStatus(422);
        $pbmBlocked->assertJsonPath('error_code', 'CIQP_NOT_CLEARED');

        // 2. Now Karantina and Syahbandar CLEARED reusing the same photo (Imigrasi remains is_required=false)
        $res2 = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'KARANTINA', 'status' => 'CLEARED', 'photo_ids' => [$photo->id]],
                        ['agency_code' => 'SYAHBANDAR', 'status' => 'CLEARED', 'photo_ids' => [$photo->id]],
                    ],
                ],
            ]
        );
        $res2->assertStatus(201);
        $res2->assertJsonPath('data.ciqp_record.status', 'CLEARED');
        $res2->assertJsonPath('data.ciqp_record.cleared_count', 3);

        // PBM trip now succeeds
        $pbmOk = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/pbm-trips"
        );
        $pbmOk->assertStatus(201);

        // 3. Rejecting one required agency re-locks overall status to REJECTED
        $res3 = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'KARANTINA', 'status' => 'REJECTED', 'notes' => 'Dokumen kadaluarsa'],
                    ],
                ],
            ]
        );
        $res3->assertStatus(201);
        $res3->assertJsonPath('data.ciqp_record.status', 'REJECTED');
        $this->assertEquals('REJECTED', CiqpRecord::where('session_checkpoint_id', $this->step1->id)->value('status'));
    }

    public function test_shared_photo_reuse_and_unlink_between_agencies(): void
    {
        Sanctum::actingAs($this->pic);

        $report = app(MovementService::class)->getOrCreateGeneralReport(
            $this->session,
            $this->step1,
            $this->pic->id
        );

        $photo = ReportPhoto::create([
            'report_id'       => $report->id,
            'field_key'       => 'foto_ciqp_approval',
            'action_key'      => 'ciqp',
            'client_event_id' => 'evt-shared-01',
            'photo_url'       => 'https://example.test/storage/ciqp-shared.jpg',
            'taken_at'        => now(),
        ]);

        // Link same photo to BEA_CUKAI and SYAHBANDAR
        $res = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'BEA_CUKAI', 'status' => 'CLEARED', 'photo_ids' => [$photo->id]],
                        ['agency_code' => 'SYAHBANDAR', 'status' => 'CLEARED', 'photo_ids' => [$photo->id]],
                    ],
                ],
            ]
        );
        $res->assertStatus(201);

        $this->assertEquals(1, ReportPhoto::where('report_id', $report->id)->count());
        $this->assertEquals(2, DB::table('ciqp_agency_photos')->where('report_photo_id', $photo->id)->count());

        // Unlink from BEA_CUKAI only -> photo still exists and remains linked to SYAHBANDAR
        $res2 = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'BEA_CUKAI', 'status' => 'IN_PROGRESS', 'photo_ids' => []],
                    ],
                ],
            ]
        );
        $res2->assertStatus(201);

        $this->assertEquals(1, ReportPhoto::where('report_id', $report->id)->count());
        $this->assertEquals(1, DB::table('ciqp_agency_photos')->where('report_photo_id', $photo->id)->count());
    }

    public function test_disabling_all_agencies_returns_422(): void
    {
        Sanctum::actingAs($this->pic);

        $res = $this->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report",
            [
                'action_key' => 'ciqp',
                'fields' => [
                    'ciqp_agencies' => [
                        ['agency_code' => 'BEA_CUKAI', 'is_required' => false],
                        ['agency_code' => 'IMIGRASI', 'is_required' => false],
                        ['agency_code' => 'KARANTINA', 'is_required' => false],
                        ['agency_code' => 'SYAHBANDAR', 'is_required' => false],
                    ],
                ],
            ]
        );

        $res->assertStatus(422);
        $res->assertJsonPath('error_code', 'CIQP_AGENCY_REQUIRED');
    }
}

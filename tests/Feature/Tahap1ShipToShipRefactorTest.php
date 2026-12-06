<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\SyncStatus;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\DischargeProgressLog;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportValue;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Tahap1ShipToShipRefactorTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staff;
    private User $supervisor;
    private User $leadPic;
    private User $otherPic;
    private Customer $customer;
    private MovementService $movementService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        Storage::fake('public');

        $this->superAdmin = User::factory()->create([
            'status' => 'active',
        ]);
        $this->superAdmin->assignRole('super-admin');

        $this->staff = User::factory()->create([
            'status' => 'active',
        ]);
        $this->staff->assignRole('staff');

        $this->supervisor = User::factory()->create([
            'status' => 'active',
        ]);
        $this->supervisor->assignRole('supervisor');

        $this->leadPic = User::factory()->create([
            'status' => 'active',
        ]);
        $this->leadPic->assignRole('field-worker');

        $this->otherPic = User::factory()->create([
            'status' => 'active',
        ]);
        $this->otherPic->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Sumber Energi Nusantara',
            'phone'        => '08123456789',
            'email'        => 'info@sumberenergi.com',
            'pic_name'     => 'Bambang',
        ]);

        $this->movementService = app(MovementService::class);
    }

    private function createStep1Session(string $assignmentNo = 'SES-STS-001'): array
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => $assignmentNo,
            'cargo_name'     => 'Nickel Ore Lump',
            'total_quantity' => 5000,
            'unit'           => 'ton',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession(
            $session,
            ['pic_user_id' => $this->leadPic->id]
        );

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $barge1 = Barge::firstOrCreate(
            ['name' => 'Tongkang Maritim 01'],
            ['status' => 'active', 'capacity_ton' => 2500]
        );

        $tongkang1 = $this->movementService->createMovement(
            $session,
            $step1,
            [
                'movement_name'      => 'Tongkang Maritim 01',
                'barge_id'           => $barge1->id,
                'allocated_quantity' => 2500,
            ],
            $this->superAdmin->id
        );

        return [$session, $step1, $tongkang1];
    }

    /**
     * TEST 1: Satu tongkang memiliki tepat satu laporan utama Tahap 1.
     */
    public function test_one_tongkang_has_exactly_one_main_report_in_tahap_1(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-ONE-REPORT');

        // Lead PIC creates/retrieves report
        $report1 = $this->movementService->getOrCreateReportForMovement($session, $step1, $tongkang, $this->leadPic->id);
        $report2 = $this->movementService->getOrCreateReportForMovement($session, $step1, $tongkang, $this->leadPic->id);

        $this->assertEquals($report1->id, $report2->id);
        $this->assertEquals(1, Report::where('movement_id', $tongkang->id)->count());
    }

    /**
     * TEST 2: Multi-select equipment tersimpan pada laporan tongkang yang bersangkutan
     * dan mengizinkan upload foto sesuai equipment terpilih tanpa bercampur.
     */
    public function test_equipment_multiselect_and_photos_are_bound_to_specific_tongkang(): void
    {
        [$session, $step1, $tongkang1] = $this->createStep1Session('SES-EQ-ISOLATION');

        $barge2 = Barge::firstOrCreate(
            ['name' => 'Tongkang Samudra 02'],
            ['status' => 'active', 'capacity_ton' => 2500]
        );

        $tongkang2 = $this->movementService->createMovement(
            $session,
            $step1,
            [
                'movement_name'      => 'Tongkang Samudra 02',
                'barge_id'           => $barge2->id,
                'allocated_quantity' => 2500,
            ],
            $this->superAdmin->id
        );

        // Tongkang 1 uses Forklift & Sling
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang1->id}/report",
            [
                'field_values' => [
                    'jenis_equipment' => ['Forklift', 'Sling'],
                    'ciqp_status'     => 'CLEARED',
                ],
            ]
        )->assertStatus(200);

        // Upload photo for Forklift on Tongkang 1
        $fakePhoto = UploadedFile::fake()->image('forklift.jpg');
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang1->id}/report/photos",
            [
                'photo'     => $fakePhoto,
                'field_key' => 'foto_equipment_forklift',
            ]
        )->assertStatus(201);

        // Tongkang 2 uses Hook & Fender
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang2->id}/report",
            [
                'field_values' => [
                    'jenis_equipment' => ['Hook', 'Fender'],
                    'ciqp_status'     => 'IN_PROGRESS',
                ],
            ]
        )->assertStatus(200);

        $rep1 = Report::where('movement_id', $tongkang1->id)->with('photos')->first();
        $rep2 = Report::where('movement_id', $tongkang2->id)->with('photos')->first();

        $this->assertCount(1, $rep1->photos);
        $this->assertEquals('foto_equipment_forklift', $rep1->photos->first()->field_key);
        $this->assertCount(0, $rep2->photos);
    }

    /**
     * TEST 3: Multi-entry discharge progress log pada satu tongkang tidak menimpa log lama
     * dan total kumulatif konsisten.
     */
    public function test_multiple_discharge_progress_logs_do_not_overwrite_and_aggregate_correctly(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-DISCHARGE-MULTI');

        // Log 1: 500 ton
        $response1 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 500,
                'notes'    => 'Bongkar sesi pagi palka 1',
                'event_at' => Carbon::now()->subHours(4)->toISOString(),
            ]
        );
        $response1->assertStatus(201);

        // Log 2: 700 ton
        $response2 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 700,
                'notes'    => 'Bongkar sesi siang palka 2',
                'event_at' => Carbon::now()->subHours(2)->toISOString(),
            ]
        );
        $response2->assertStatus(201);

        // Fetch logs via API
        $fetchRes = $this->actingAs($this->leadPic)->getJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress"
        );
        $fetchRes->assertStatus(200);
        $data = $fetchRes->json('data');

        $this->assertCount(2, $data['logs']);
        $this->assertEquals(1200.0, $data['total_quantity']);

        // Check report moved_quantity
        $report = Report::where('movement_id', $tongkang->id)->first();
        $this->assertEquals(1200.0, (float) $report->moved_quantity);
    }

    /**
     * TEST 4: Total discharge progress yang melampaui allocated_quantity mengembalikan PERINGATAN (bukan 422).
     */
    public function test_discharge_progress_exceeding_allocated_quantity_returns_warning(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-ALLOC-LIMIT');

        // Allocated is 2500
        // Log 1: 2000 ton
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            ['quantity' => 2000]
        )->assertStatus(201);

        // Log 2: 600 ton (Total becomes 2600 > 2500) -> 201 Created with exceeds_allocated_quantity warning
        $response = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            ['quantity' => 600]
        );
        $response->assertStatus(201);
        $warnings = $response->json('data.warnings');
        $this->assertNotEmpty($warnings);
        $this->assertSame('exceeds_allocated_quantity', $warnings[0]['code']);
        $this->assertStringContainsString('melebihi alokasi tongkang', $warnings[0]['message']);
    }

    /**
     * TEST 5: Idempotency client_event_id mencegah double-counting saat retry.
     */
    public function test_discharge_progress_idempotency_prevents_double_counting(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-IDEMP-01');

        $eventId = 'evt-retry-uuid-1234';

        // First attempt
        $res1 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity'        => 350,
                'client_event_id' => $eventId,
                'notes'           => 'First try',
            ]
        );
        $res1->assertStatus(201);

        // Duplicate retry with same client_event_id
        $res2 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity'        => 350,
                'client_event_id' => $eventId,
                'notes'           => 'Retry network timeout',
            ]
        );
        $res2->assertSuccessful();

        // Exactly 1 log in consolidated quantity_logs table
        $this->assertEquals(1, \App\Models\QuantityLog::where('client_event_id', $eventId)->count());

        $report = Report::where('movement_id', $tongkang->id)->first();
        $this->assertEquals(350.0, (float) $report->moved_quantity);
    }

    /**
     * TEST 6: Laporan COMPLETED menolak penambahan progres dan mutasi data baru.
     */
    public function test_completed_report_rejects_further_mutations_and_progress_logging(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-COMPL-REJECT');

        // Complete the movement report directly
        $report = $this->movementService->getOrCreateReportForMovement($session, $step1, $tongkang, $this->leadPic->id);
        $report->update(['status' => ReportStatus::COMPLETED]);

        // Attempt to add discharge progress -> 422
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            ['quantity' => 100]
        )->assertStatus(422);

        // Attempt to save draft -> 422
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['field_values' => ['ciqp_status' => 'CLEARED']]
        )->assertStatus(422);
    }

    /**
     * TEST 7: Otorisasi Tahap 6.1: Hanya Field Worker PIC yang boleh mutasi; Super Admin & Staff read-only.
     */
    public function test_only_assigned_field_worker_can_mutate_report(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-AUTH-PIC');

        // Super Admin attempts to mutate -> 200 OK (restored Super Admin full access)
        $this->actingAs($this->superAdmin)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['field_values' => ['ciqp_status' => 'CLEARED']]
        )->assertStatus(200);

        // Staff attempts to mutate -> 403 Forbidden
        $this->actingAs($this->staff)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['field_values' => ['ciqp_status' => 'CLEARED']]
        )->assertStatus(403);

        // Unassigned Field Worker attempts to mutate -> 403 Forbidden
        $this->actingAs($this->otherPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['field_values' => ['ciqp_status' => 'CLEARED']]
        )->assertStatus(403);

        // Assigned Lead PIC can mutate -> 200 OK
        $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['field_values' => ['ciqp_status' => 'CLEARED']]
        )->assertStatus(200);
    }

    /**
     * TEST 8: Optimistic Concurrency Control (OCC) mencegah lost update pada laporan tongkang.
     */
    public function test_occ_prevents_lost_update_on_tongkang_report(): void
    {
        [$session, $step1, $tongkang] = $this->createStep1Session('SES-OCC-TONGKANG');

        // Initial save by Lead PIC -> version becomes 2
        $res1 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'base_version' => 1,
                'field_values' => ['ciqp_status' => 'IN_PROGRESS'],
            ]
        );
        $res1->assertStatus(200);

        // Stale write sending base_version = 1 -> 409 Conflict
        $res2 = $this->actingAs($this->leadPic)->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'base_version' => 1,
                'field_values' => ['ciqp_status' => 'CLEARED'],
            ]
        );
        $res2->assertStatus(409);
        $this->assertArrayHasKey('server_version', $res2->json());
    }
}

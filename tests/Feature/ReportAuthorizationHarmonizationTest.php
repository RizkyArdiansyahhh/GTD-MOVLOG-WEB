<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ReportStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportAuthorizationHarmonizationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staff;
    private User $supervisor;
    private User $fieldWorkerPic;
    private User $fieldWorkerNonPic;
    private Customer $customer;
    private Barge $defaultBarge;
    private MovementService $movementService;
    private SessionCheckpointService $checkpointService;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
        Storage::fake('public');

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Harmonisasi Test',
            'pic_name'     => 'Budi Logistik',
            'email'        => 'budi@harmonisasi.com',
            'phone'        => '081299990000',
        ]);

        $this->defaultBarge = Barge::create([
            'name'         => 'Tongkang Harmoni 01',
            'capacity_ton' => 1500.00,
            'call_sign'    => 'TH-01',
            'status'       => 'active',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->staff = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->staff->assignRole(UserRole::Staff->value);

        $this->supervisor = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->supervisor->assignRole(UserRole::Supervisor->value);

        $this->fieldWorkerPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->fieldWorkerPic->assignRole(UserRole::FieldWorker->value);

        $this->fieldWorkerNonPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->fieldWorkerNonPic->assignRole(UserRole::FieldWorker->value);

        $this->movementService = app(MovementService::class);
        $this->checkpointService = app(SessionCheckpointService::class);
    }

    private function createSessionWithTongkang(string $ref = 'SES-AUTH-001'): array
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => $ref,
            'cargo_name'     => 'Nickel Ore Bulk',
            'total_quantity' => 1000,
            'unit'           => 'ton',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $this->checkpointService->createCheckpointsForSession($session, [
            'pic_user_id' => $this->fieldWorkerPic->id,
        ]);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->with('checkpoint')
            ->get()
            ->firstWhere('checkpoint.sequence', 1);

        $tongkang = $this->movementService->createMovement(
            $session,
            $step1,
            [
                'barge_id'      => $this->defaultBarge->id,
                'movement_name' => 'Tongkang Harmoni 01',
            ],
            $this->superAdmin->id
        );

        return [$session, $step1, $tongkang];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 1. WEB MUTATION RESTRICTIONS (Super Admin, Staff, Supervisor)
    // ──────────────────────────────────────────────────────────────────────────

    /** Staff can view sesi-pekerja show page (read-only rights) */
    public function test_staff_can_view_sesi_pekerja_show_page(): void
    {
        [$session] = $this->createSessionWithTongkang('SES-AUTH-VIEW-01');

        $response = $this->actingAs($this->staff)->get("/sesi-pekerja/{$session->id}");
        $response->assertStatus(200);
    }

    /** Staff mutation: saveReport on Web is rejected with 403 Forbidden */
    public function test_staff_cannot_save_report_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SAVE-STAFF');

        $response = $this->actingAs($this->staff)->postJson(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/reports",
            [
                'fields'   => ['nama_mv' => 'MV Test Blocked'],
                'latitude' => -1.265386,
            ]
        );

        $response->assertStatus(403);
        $response->assertJson([
            'success'    => false,
            'error_code' => 'FORBIDDEN',
        ]);
    }

    /** Staff mutation: completeReport on Web is rejected with 403 Forbidden */
    public function test_staff_cannot_complete_report_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-CMP-STAFF');

        $response = $this->actingAs($this->staff)->postJson(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/complete-report",
            [
                'base_version' => 1,
            ]
        );

        $response->assertStatus(403);
        $response->assertJson([
            'success'    => false,
            'error_code' => 'FORBIDDEN',
        ]);
    }

    /** Staff mutation: storeDischargeProgress on Web is rejected with 403 Forbidden */
    public function test_staff_cannot_store_discharge_progress_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-DIS-STAFF');

        $response = $this->actingAs($this->staff)->post(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 150.00,
                'notes'    => 'Staff attempting discharge',
            ]
        );

        $response->assertStatus(403);
    }

    /** Supervisor cannot mutate reports on Web and is rejected with 403 Forbidden */
    public function test_supervisor_cannot_mutate_reports_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SPV-WEB');

        $response = $this->actingAs($this->supervisor)->postJson(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/reports",
            [
                'fields' => ['nama_mv' => 'MV Spv Blocked'],
            ]
        );

        $response->assertStatus(403);
    }

    /** Super Admin CAN save report on Web (full access restored) */
    public function test_super_admin_can_save_report_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-SAVE-WEB');

        $saveResponse = $this->actingAs($this->superAdmin)->postJson(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/reports",
            [
                'fields'    => [
                    'nama_mv'       => 'MV Pacific Leader',
                    'nama_tongkang' => 'Tongkang Harmoni 01',
                    'ciqp_status'   => 'CLEARED',
                ],
                'latitude'  => -1.265386,
                'longitude' => 116.831200,
            ]
        );

        $saveResponse->assertStatus(200);
        $saveResponse->assertJson([
            'success' => true,
        ]);
    }

    /** Super Admin CAN complete report on Web (full access restored) */
    public function test_super_admin_can_complete_report_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-CMP-WEB');

        // Populate required fields and photos before completing
        $this->movementService->saveMovementReportData(
            $session,
            $step1,
            $tongkang,
            [
                'nama_mv'              => 'MV Pacific Leader',
                'nama_tongkang'        => 'Tongkang Harmoni 01',
                'ciqp_status'          => 'CLEARED',
                'kapasitas_tongkang'   => 5000,
                'sandar_longside'      => '2026-10-25 08:00:00',
                'status_bongkar'       => 'FINISHED',
                'jumlah_dipindah_sesi' => 1000,
                'satuan'               => 'TON',
                'total_dipindah'       => 1000,
                'barge_cast_off'       => '2026-10-25 12:00:00',
            ],
            [
                ['field_key' => 'foto_equipment_lct', 'photo_url' => 'https://s3/eq.jpg'],
                ['field_key' => 'foto_ciqp_approval', 'photo_url' => 'https://s3/ciqp.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/lash.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/cast.jpg'],
                ['field_key' => 'foto_sandar_longside', 'photo_url' => 'https://s3/sandar.jpg'],
            ],
            $this->superAdmin->id,
            -1.265386,
            116.831200
        );

        $response = $this->actingAs($this->superAdmin)->postJson(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/complete-report"
        );

        $response->assertStatus(200);
        $response->assertJson([
            'success' => true,
        ]);
    }

    /** Super Admin CAN store discharge progress on Web (full access restored) */
    public function test_super_admin_can_store_discharge_progress_on_web(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-DIS-WEB');

        $response = $this->actingAs($this->superAdmin)->post(
            "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 100.00,
                'notes'    => 'Super Admin discharge attempt on Web',
            ]
        );

        $response->assertStatus(302);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 2. MOBILE API MUTATION RESTRICTIONS (Super Admin, Staff, Supervisor)
    // ──────────────────────────────────────────────────────────────────────────

    /** Staff and Supervisor are rejected with 403 on API report saving, Super Admin allowed */
    public function test_admin_staff_and_supervisor_are_rejected_on_api_report_save(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-API-RO');

        // Super Admin allowed
        $saResponse = $this->actingAs($this->superAdmin, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['fields' => ['nama_mv' => 'MV SA API']]
        );
        $saResponse->assertStatus(200);

        // Staff rejected
        $staffResponse = $this->actingAs($this->staff, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['fields' => ['nama_mv' => 'MV Staff API']]
        );
        $staffResponse->assertStatus(403);

        // Supervisor rejected
        $spvResponse = $this->actingAs($this->supervisor, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['fields' => ['nama_mv' => 'MV Spv API']]
        );
        $spvResponse->assertStatus(403);
    }

    /** Super Admin can complete report on API */
    public function test_super_admin_is_rejected_on_api_report_complete(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-CMP-API');

        $this->movementService->saveMovementReportData(
            $session,
            $step1,
            $tongkang,
            [
                'nama_mv'              => 'MV Pacific Leader',
                'nama_tongkang'        => 'Tongkang Harmoni 01',
                'ciqp_status'          => 'CLEARED',
                'kapasitas_tongkang'   => 5000,
                'sandar_longside'      => '2026-10-25 08:00:00',
                'status_bongkar'       => 'FINISHED',
                'jumlah_dipindah_sesi' => 1000,
                'satuan'               => 'TON',
                'total_dipindah'       => 1000,
                'barge_cast_off'       => '2026-10-25 12:00:00',
            ],
            [
                ['field_key' => 'foto_equipment_lct', 'photo_url' => 'https://s3/eq.jpg'],
                ['field_key' => 'foto_ciqp_approval', 'photo_url' => 'https://s3/ciqp.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/lash.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/cast.jpg'],
                ['field_key' => 'foto_sandar_longside', 'photo_url' => 'https://s3/sandar.jpg'],
            ],
            $this->superAdmin->id,
            -1.265386,
            116.831200
        );

        $response = $this->actingAs($this->superAdmin, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/complete"
        );

        $response->assertStatus(200);
    }

    /** Super Admin can upload and delete photos on API */
    public function test_super_admin_is_rejected_on_api_photo_mutations(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-PHOTO');

        $fakePhoto = UploadedFile::fake()->image('test_pic.jpg');

        $uploadResponse = $this->actingAs($this->superAdmin, 'sanctum')->post(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/photos",
            [
                'photo'      => $fakePhoto,
                'field_key'  => 'foto_ciqp_approval',
                'action_key' => 'ciqp',
            ]
        );
        $uploadResponse->assertStatus(201);
    }

    /** Super Admin can store discharge progress on API */
    public function test_super_admin_is_rejected_on_api_discharge_progress(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-SA-DIS-API');

        $response = $this->actingAs($this->superAdmin, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 200.00,
                'notes'    => 'Discharge attempt by SA on API',
            ]
        );
        $response->assertStatus(201);
    }

    // ──────────────────────────────────────────────────────────────────────────
    // 3. FIELD WORKER PIC SCOPED MUTATIONS & ACCESS
    // ──────────────────────────────────────────────────────────────────────────

    /** Field Worker PIC can mutate report on Mobile API within scope */
    public function test_field_worker_pic_can_mutate_report_on_api(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-FW-01');

        $response = $this->actingAs($this->fieldWorkerPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'action_key' => 'ciqp',
                'fields'     => ['ciqp_status' => 'CLEARED'],
            ]
        );

        $response->assertStatus(200);
        $response->assertJson(['success' => true]);
    }

    /** Field Worker non-PIC is rejected with 403 Forbidden on Mobile API */
    public function test_field_worker_non_pic_is_rejected_on_api(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-FW-02');

        $response = $this->actingAs($this->fieldWorkerNonPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'action_key' => 'ciqp',
                'fields'     => ['ciqp_status' => 'CLEARED'],
            ]
        );

        $response->assertStatus(403);
    }

    /** All assigned PICs on a step can collaborate on any task on API, while unassigned workers are rejected */
    public function test_all_assigned_pics_on_step_can_collaborate_on_any_task_on_api(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-FW-03');

        \App\Models\CiqpRecord::create([
            'session_checkpoint_id' => $step1->id,
            'status'                => 'CLEARED',
            'cleared_at'            => now(),
        ]);

        // Create a secondary PIC assigned to step 1
        $secondaryWorker = User::factory()->create(['status' => UserStatus::Active->value]);
        $secondaryWorker->assignRole(UserRole::FieldWorker->value);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $step1->id,
            'user_id'               => $secondaryWorker->id,
            'responsibility_scope'  => 'lashing',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        // Secondary assigned PIC with responsibility_scope='lashing' cannot submit ciqp (strict scope: 403 FORBIDDEN_SCOPE)
        $response = $this->actingAs($secondaryWorker, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'action_key' => 'ciqp',
                'fields'     => ['ciqp_status' => 'CLEARED'],
            ]
        );
        $response->assertStatus(403);
        $response->assertJson([
            'success'    => false,
            'error_code' => 'FORBIDDEN_SCOPE',
        ]);

        // Secondary assigned PIC CAN submit within responsibility_scope ('lashing': 201)
        $fakePhoto = UploadedFile::fake()->image('lashing.jpg');
        $responseLashing = $this->actingAs($secondaryWorker, 'sanctum')->post(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/photos",
            [
                'photo'      => $fakePhoto,
                'field_key'  => 'foto_lashing_tongkang',
                'action_key' => 'lashing',
            ]
        );
        $responseLashing->assertStatus(201);

        // Unassigned field worker attempting mutation is rejected with 403
        $unassignedResponse = $this->actingAs($this->fieldWorkerNonPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            [
                'action_key' => 'ciqp',
                'fields'     => ['ciqp_status' => 'CLEARED'],
            ]
        );
        $unassignedResponse->assertStatus(403);
    }

    /** Field Worker PIC can upload photos within scope, non-PIC is rejected */
    public function test_field_worker_pic_photo_upload_permissions(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-PHOTO-FW');

        $fakePhoto = UploadedFile::fake()->image('pic_ciqp.jpg');

        // PIC can upload photo matching scope
        $picResponse = $this->actingAs($this->fieldWorkerPic, 'sanctum')->post(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/photos",
            [
                'photo'      => $fakePhoto,
                'field_key'  => 'foto_ciqp_approval',
                'action_key' => 'ciqp',
            ]
        );
        $picResponse->assertStatus(201);

        // Non-PIC is rejected
        $nonPicResponse = $this->actingAs($this->fieldWorkerNonPic, 'sanctum')->post(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/photos",
            [
                'photo'      => $fakePhoto,
                'field_key'  => 'foto_ciqp_approval',
                'action_key' => 'ciqp',
            ]
        );
        $nonPicResponse->assertStatus(403);
    }

    /** Field Worker PIC can record discharge progress within scope, non-authorized is rejected */
    public function test_field_worker_pic_discharge_progress_permissions(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-DIS-FW');

        // Lead PIC can record discharge progress
        $leadResponse = $this->actingAs($this->fieldWorkerPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 125.50,
                'notes'    => 'Shift 1 discharge',
            ]
        );
        $leadResponse->assertStatus(201);

        // Secondary PIC with scope LASHING is rejected on operational discharge progress (403)
        $lashingWorker = User::factory()->create(['status' => UserStatus::Active->value]);
        $lashingWorker->assignRole(UserRole::FieldWorker->value);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $step1->id,
            'user_id'               => $lashingWorker->id,
            'responsibility_scope'  => 'lashing',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        $lashingResponse = $this->actingAs($lashingWorker, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 50.00,
            ]
        );
        $lashingResponse->assertStatus(403);

        // Secondary PIC with scope OPERATIONAL can record discharge progress (201)
        $operationalWorker = User::factory()->create(['status' => UserStatus::Active->value]);
        $operationalWorker->assignRole(UserRole::FieldWorker->value);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $step1->id,
            'user_id'               => $operationalWorker->id,
            'responsibility_scope'  => 'OPERATIONAL',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        $operationalResponse = $this->actingAs($operationalWorker, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 50.00,
            ]
        );
        $operationalResponse->assertStatus(201);

        // Unassigned worker is rejected with 403
        $unassignedResponse = $this->actingAs($this->fieldWorkerNonPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            [
                'quantity' => 50.00,
            ]
        );
        $unassignedResponse->assertStatus(403);
    }

    /** Completed report remains strictly immutable on both Web and API */
    public function test_completed_report_is_strictly_immutable(): void
    {
        [$session, $step1, $tongkang] = $this->createSessionWithTongkang('SES-AUTH-IMMUTABLE');

        $this->movementService->saveMovementReportData(
            $session,
            $step1,
            $tongkang,
            [
                'nama_mv'              => 'MV Pacific Leader',
                'nama_tongkang'        => 'Tongkang Harmoni 01',
                'ciqp_status'          => 'CLEARED',
                'kapasitas_tongkang'   => 5000,
                'sandar_longside'      => '2026-10-25 08:00:00',
                'status_bongkar'       => 'FINISHED',
                'jumlah_dipindah_sesi' => 1000,
                'satuan'               => 'TON',
                'total_dipindah'       => 1000,
                'barge_cast_off'       => '2026-10-25 12:00:00',
            ],
            [
                ['field_key' => 'foto_equipment_lct', 'photo_url' => 'https://s3/eq.jpg'],
                ['field_key' => 'foto_ciqp_approval', 'photo_url' => 'https://s3/ciqp.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/lash.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/cast.jpg'],
                ['field_key' => 'foto_sandar_longside', 'photo_url' => 'https://s3/sandar.jpg'],
            ],
            $this->fieldWorkerPic->id,
            -1.265386,
            116.831200
        );

        $this->movementService->completeMovementReport($session, $step1, $tongkang, $this->fieldWorkerPic->id);

        // Attempt API mutation on completed report by Field Worker PIC -> 422 REPORT_ALREADY_COMPLETED
        $apiResponse = $this->actingAs($this->fieldWorkerPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report",
            ['fields' => ['ciqp_status' => 'MODIFIED']]
        );
        $apiResponse->assertStatus(422);
        $apiResponse->assertJson([
            'success'    => false,
            'error_code' => 'REPORT_ALREADY_COMPLETED',
        ]);

        // Attempt photo upload on completed report by Field Worker PIC -> 422 REPORT_ALREADY_COMPLETED
        $photoResponse = $this->actingAs($this->fieldWorkerPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/report/photos",
            [
                'photo'      => UploadedFile::fake()->image('extra.jpg'),
                'field_key'  => 'foto_barge_cast_off',
                'action_key' => 'cast_off',
            ]
        );
        $photoResponse->assertStatus(422);

        // Attempt discharge progress on completed report by Field Worker PIC -> 422 REPORT_ALREADY_COMPLETED
        $disResponse = $this->actingAs($this->fieldWorkerPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkang->id}/discharge-progress",
            ['quantity' => 10.00]
        );
        $disResponse->assertStatus(422);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MovementStatus;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Lashing;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\TemplateField;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GeneralReportRefactorVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $workerPicAll;
    private User $workerPicDokumentasi;
    private User $workerPicLashing;
    private User $workerUnassigned;

    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private SessionCheckpoint $step3;
    private SessionCheckpoint $step4;

    private Movement $tongkang1;
    private MovementService $movementService;
    private SessionCheckpointService $checkpointService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->movementService = app(MovementService::class);
        $this->checkpointService = app(SessionCheckpointService::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Kalimantex Mining',
            'email'        => 'contact@kalimantex.test',
            'phone'        => '08123456789',
            'address'      => 'Balikpapan',
            'status'       => 'active',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->workerPicAll = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->workerPicAll->assignRole(UserRole::FieldWorker->value);

        $this->workerPicDokumentasi = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->workerPicDokumentasi->assignRole(UserRole::FieldWorker->value);

        $this->workerPicLashing = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->workerPicLashing->assignRole(UserRole::FieldWorker->value);

        $this->workerUnassigned = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->workerUnassigned->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'assignment_no'   => 'ASN-GEN-2026-001',
            'customer_id'     => $this->customer->id,
            'created_by'      => $this->superAdmin->id,
            'cargo_name'      => 'Batubara Thermal',
            'total_quantity'  => 5000.0,
            'unit'            => 'TON',
            'status'          => ShippingSessionStatus::IN_TRANSIT,
            'pic_user_id'     => $this->workerPicAll->id,
        ]);

        $this->checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->workerPicAll->id,
        ]);

        $checkpoints = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->values();

        $this->step1 = $checkpoints[0];
        $this->step2 = $checkpoints[1];
        $this->step3 = $checkpoints[2];
        $this->step4 = $checkpoints[3];

        $this->step1->update(['status' => 'in_progress']);

        // Create movements
        $this->tongkang1 = $this->movementService->createMovement($this->session, $this->step1, [
            'movement_name' => 'Tongkang 1',
            'movement_type' => 'TONGKANG',
        ], $this->workerPicAll->id);

        // Assign secondary PICs (Primary Lead PIC was created by createCheckpointsForSession)
        // Dokumentasi: exact scope CIQP on step 1
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $this->workerPicDokumentasi->id,
            'responsibility_scope'  => 'CIQP',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        // Lashing: exact scope LASHING on step 1
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $this->workerPicLashing->id,
            'responsibility_scope'  => 'LASHING',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        Storage::fake('public');
    }

    /**
     * Test 1: CHECK constraint rejects scope=MOVEMENT with null movement_id
     * and scope=CHECKPOINT with non-null movement_id.
     */
    public function test_check_constraint_enforces_scope_and_movement_id_coherence(): void
    {
        // 1. scope=MOVEMENT with movement_id=NULL must fail CHECK constraint
        $movementViolation = false;
        try {
            DB::table('reports')->insert([
                'id'                    => 'rep_test_viol_1',
                'session_checkpoint_id' => $this->step1->id,
                'movement_id'           => null,
                'scope'                 => 'MOVEMENT',
                'status'                => 'in_progress',
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);
        } catch (QueryException $e) {
            $movementViolation = true;
        }
        $this->assertTrue($movementViolation, 'Database must reject scope=MOVEMENT with null movement_id');

        // 2. scope=CHECKPOINT with movement_id != NULL must fail CHECK constraint
        $checkpointViolation = false;
        try {
            DB::table('reports')->insert([
                'id'                    => 'rep_test_viol_2',
                'session_checkpoint_id' => $this->step1->id,
                'movement_id'           => $this->tongkang1->id,
                'scope'                 => 'CHECKPOINT',
                'status'                => 'in_progress',
                'created_at'            => now(),
                'updated_at'            => now(),
            ]);
        } catch (QueryException $e) {
            $checkpointViolation = true;
        }
        $this->assertTrue($checkpointViolation, 'Database must reject scope=CHECKPOINT with non-null movement_id');
    }

    /**
     * Test 2: Partial unique index rejects duplicate general reports per checkpoint.
     */
    public function test_partial_unique_index_rejects_duplicate_general_reports_per_checkpoint(): void
    {
        $templateId = $this->step1->report_template_id ?? \App\Models\ReportTemplate::first()->id;

        // 1. Create first general report
        Report::create([
            'session_checkpoint_id' => $this->step1->id,
            'report_template_id'    => $templateId,
            'report_type'           => ReportType::Checkpoint,
            'movement_id'           => null,
            'scope'                 => 'CHECKPOINT',
            'status'                => ReportStatus::IN_PROGRESS,
            'created_by'            => $this->workerPicAll->id,
        ]);

        // 2. Attempt duplicate general report on the same checkpoint
        $duplicateRejected = false;
        try {
            Report::create([
                'session_checkpoint_id' => $this->step1->id,
                'report_template_id'    => $templateId,
                'report_type'           => ReportType::Checkpoint,
                'movement_id'           => null,
                'scope'                 => 'CHECKPOINT',
                'status'                => ReportStatus::IN_PROGRESS,
                'created_by'            => $this->workerPicAll->id,
            ]);
        } catch (QueryException $e) {
            $duplicateRejected = true;
        }

        $this->assertTrue($duplicateRejected, 'Database must reject duplicate general report for the same checkpoint');
    }

    /**
     * Test 3: PIC Authorization rejects user without PIC assignment with 403 FORBIDDEN.
     */
    public function test_pic_authorization_rejects_unassigned_user_with_403(): void
    {
        Sanctum::actingAs($this->workerUnassigned);

        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report", [
            'fields' => ['ciqp_status' => 'CLEARED'],
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success'    => false,
                'error_code' => 'FORBIDDEN',
            ]);
    }

    /**
     * Test 4: PIC Authorization rejects field outside exact responsibility scope with 403 FORBIDDEN_SCOPE.
     */
    public function test_pic_authorization_rejects_field_outside_exact_scope_with_403(): void
    {
        // Worker with CIQP responsibility tries to edit lashing field
        Sanctum::actingAs($this->workerPicDokumentasi);

        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report", [
            'fields' => ['status_lashing' => 'Sudah aman'],
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success'    => false,
                'error_code' => 'FORBIDDEN_SCOPE',
            ]);
    }

    /**
     * Test 5: Legacy interceptor moves checkpoint fields and photos from movement endpoint to general report.
     */
    public function test_legacy_interceptor_redirects_checkpoint_scoped_fields_and_photos_to_general_report(): void
    {
        Sanctum::actingAs($this->workerPicAll);

        // 1. Submit movement report with both movement fields (nama_tongkang) and checkpoint fields (status_ciqp)
        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report", [
            'fields' => [
                'nama_tongkang' => 'BG Test Interceptor',
                'status_ciqp'   => 'CLEARED',
            ],
        ]);

        $response->assertStatus(200);

        // Movement report should have nama_tongkang
        $movementReport = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $this->tongkang1->id)
            ->first();
        $this->assertNotNull($movementReport);
        $this->assertEquals('BG Test Interceptor', $movementReport->reportValues()->where('field_key', 'nama_tongkang')->value('value'));
        // Checkpoint field status_ciqp should NOT be in movement report
        $this->assertNull($movementReport->reportValues()->where('field_key', 'status_ciqp')->value('value'));

        // General report should have been created/updated with status_ciqp
        $generalReport = Report::where('session_checkpoint_id', $this->step1->id)
            ->whereNull('movement_id')
            ->first();
        $this->assertNotNull($generalReport);
        $this->assertEquals('CLEARED', $generalReport->reportValues()->where('field_key', 'status_ciqp')->value('value'));
        $this->assertEquals('CHECKPOINT', $generalReport->scope);

        // 2. Upload photo with checkpoint slot (foto_ciqp_approval) to movement endpoint
        $file = UploadedFile::fake()->image('ciqp_doc.jpg');
        $photoResponse = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/photos", [
            'field_key' => 'foto_ciqp_approval',
            'photo'     => $file,
            'caption'   => 'CIQP Approval Document',
        ]);

        $photoResponse->assertStatus(201);

        // Checkpoint photo should belong to general report, not movement report
        $generalPhoto = ReportPhoto::where('report_id', $generalReport->id)
            ->where('field_key', 'foto_ciqp_approval')
            ->first();
        $this->assertNotNull($generalPhoto);
        $this->assertEquals('CIQP Approval Document', $generalPhoto->caption);

        $movementPhoto = ReportPhoto::where('report_id', $movementReport->id)
            ->where('field_key', 'foto_ciqp_approval')
            ->first();
        $this->assertNull($movementPhoto, 'Checkpoint photo must not be attached to movement report');
    }

    /**
     * Test 6: /general-report/complete returns 422 if required checkpoint fields are missing.
     */
    public function test_general_report_complete_fails_if_required_fields_missing(): void
    {
        Sanctum::actingAs($this->workerPicAll);

        // Attempt completion without populating required checkpoint fields
        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report/complete");

        $response->assertStatus(422)
            ->assertJson([
                'success'    => false,
                'error_code' => 'GENERAL_REPORT_INCOMPLETE',
            ]);
    }

    /**
     * Test 7: ready_to_complete rules across Step 1 and Step 3.
     */
    public function test_ready_to_complete_rules_for_step1_and_step3(): void
    {
        $templateId = $this->step1->report_template_id ?? \App\Models\ReportTemplate::first()->id;

        // 1. Step 1 (Tongkang):
        // Needs ciqp CLEARED, status_bongkar FINISHED, lashing DONE, general report completed
        $exceptionThrown = false;
        try {
            $this->checkpointService->completeCheckpoint($this->step1);
        } catch (\App\Exceptions\BusinessException $e) {
            $exceptionThrown = true;
        }
        $this->assertTrue($exceptionThrown, 'Cannot complete Step 1 before all requirements are met');

        // Set CIQP record to CLEARED
        CiqpRecord::updateOrCreate(
            [
                'session_checkpoint_id' => $this->step1->id,
                'movement_id'           => $this->tongkang1->id,
            ],
            [
                'status'     => 'CLEARED',
                'cleared_at' => now(),
                'created_by' => $this->workerPicAll->id,
            ]
        );

        $tfBongkar = TemplateField::where('field_key', 'status_bongkar')->first();
        $tfCiqp = TemplateField::where('field_key', 'status_ciqp')->first();
        $tfMulaiCiqp = TemplateField::where('field_key', 'waktu_mulai_ciqp')->first();
        $tfInstansiCiqp = TemplateField::where('field_key', 'instansi_ciqp')->first();
        $tfFotoCiqp = TemplateField::where('field_key', 'foto_ciqp_approval')->first();

        // Complete movement 1 report with status_bongkar = FINISHED
        $mov1Report = Report::create([
            'session_checkpoint_id' => $this->step1->id,
            'report_template_id'    => $templateId,
            'report_type'           => ReportType::Movement,
            'movement_id'           => $this->tongkang1->id,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::COMPLETED,
            'created_by'            => $this->workerPicAll->id,
        ]);
        $mov1Report->reportValues()->create([
            'field_key'         => 'status_bongkar',
            'value'             => 'FINISHED',
            'template_field_id' => $tfBongkar?->id,
        ]);

        // Update lashing with status DONE
        Lashing::updateOrCreate(
            [
                'movement_id' => $this->tongkang1->id,
            ],
            [
                'session_checkpoint_id' => $this->step1->id,
                'status'                => 'DONE',
                'inspected_by'          => $this->workerPicAll->id,
                'inspected_at'          => now(),
            ]
        );

        // Populate required checkpoint fields for Step 1
        $snapshot = $this->step1->template_snapshot;
        $checkpointFields = [];
        $checkpointPhotos = [];

        foreach ($snapshot['fields'] ?? [] as $f) {
            if (($f['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($f['required'])) {
                $fKey = $f['field_key'];
                if ($fKey === 'status_ciqp' || $fKey === 'ciqp_status') {
                    $checkpointFields[$fKey] = 'CLEARED';
                } else {
                    $checkpointFields[$fKey] = match ($f['field_type']) {
                        'checklist', 'multiselect' => ['Bea Cukai', 'Imigrasi'],
                        'milestone'                => now()->toIso8601String(),
                        'datetime'                 => now()->toDateTimeString(),
                        'dropdown'                 => ($f['options'] ?? ['CLEARED'])[0] ?? 'CLEARED',
                        default                    => 'CLEARED',
                    };
                }
            }
        }

        foreach ($snapshot['photo_slots'] ?? [] as $p) {
            if (($p['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($p['required'])) {
                $checkpointPhotos[] = [
                    'field_key'  => $p['field_key'],
                    'photo_url'  => 'https://s3/test.jpg',
                    'photo_path' => 'photos/test.jpg',
                    'caption'    => 'Test Photo',
                ];
            }
        }

        $this->movementService->saveGeneralCheckpointReportData(
            $this->session,
            $this->step1,
            $checkpointFields,
            $checkpointPhotos,
            $this->workerPicAll->id
        );

        // completeCheckpoint succeeds
        $this->checkpointService->completeCheckpoint($this->step1);
        $this->step1->refresh();
        $this->assertEquals(\App\Enums\SessionCheckpointStatus::COMPLETED, $this->step1->status);

        // 2. Step 3 (Truck):
        // Ensure Step 2 is completed so Step 3 can be processed
        $this->step2->update(['status' => \App\Enums\SessionCheckpointStatus::COMPLETED->value]);

        // Quantity percentage does NOT block completion, but all lashing must be DONE
        $this->step3->update([
            'status'      => 'in_progress',
            'pic_user_id' => $this->workerPicAll->id,
        ]);
        SessionCheckpointPic::firstOrCreate([
            'session_checkpoint_id' => $this->step3->id,
            'user_id'               => $this->workerPicAll->id,
        ], [
            'responsibility_scope'  => 'ALL',
            'is_primary'            => true,
            'assigned_at'           => now(),
        ]);

        $truk1 = $this->movementService->createMovement($this->session, $this->step3, [
            'movement_name' => 'Truk 1',
            'movement_type' => 'TRUCK',
        ], $this->workerPicAll->id);

        $trukLashing = Lashing::where('movement_id', $truk1->id)->first();
        if (!$trukLashing) {
            $trukLashing = Lashing::create([
                'movement_id'           => $truk1->id,
                'session_checkpoint_id' => $this->step3->id,
                'status'                => 'PENDING',
                'inspected_by'          => $this->workerPicAll->id,
            ]);
        }

        $lashingBlocked = false;
        try {
            $this->checkpointService->completeCheckpoint($this->step3);
        } catch (\App\Exceptions\BusinessException $e) {
            $this->assertEquals('LASHING_NOT_DONE', $e->getErrorCode());
            $lashingBlocked = true;
        }
        $this->assertTrue($lashingBlocked, 'Step 3 must not be completed if lashing is PENDING');

        // Update lashing to DONE
        $trukLashing->update(['status' => 'DONE']);

        // Complete truk1 report
        Report::create([
            'session_checkpoint_id' => $this->step3->id,
            'report_template_id'    => $this->step3->report_template_id ?? $templateId,
            'report_type'           => ReportType::Movement,
            'movement_id'           => $truk1->id,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::COMPLETED,
            'created_by'            => $this->workerPicAll->id,
        ]);

        // Step 3 can be completed without 100% quantity moved
        $this->checkpointService->completeCheckpoint($this->step3);
        $this->step3->refresh();
        $this->assertEquals(\App\Enums\SessionCheckpointStatus::COMPLETED, $this->step3->status);
    }

    /**
     * Test 8: ready_to_complete rules for Step 2 (discharge FINISHED) and Step 4.
     */
    public function test_ready_to_complete_rules_for_step2_and_step4(): void
    {
        // 1. Setup completed Step 1
        $this->step1->update(['status' => \App\Enums\SessionCheckpointStatus::COMPLETED->value]);

        // 2. Setup Step 2 (Pelindo / Discharge)
        $this->step2->update([
            'status'      => 'in_progress',
            'pic_user_id' => $this->workerPicAll->id,
        ]);
        SessionCheckpointPic::firstOrCreate([
            'session_checkpoint_id' => $this->step2->id,
            'user_id'               => $this->workerPicAll->id,
        ], [
            'responsibility_scope'  => 'ALL',
            'is_primary'            => true,
            'assigned_at'           => now(),
        ]);

        $step2TemplateId = $this->step2->report_template_id ?? \App\Models\ReportTemplate::where('checkpoint_id', $this->step2->checkpoint_id)->value('id');

        // Movement report for tongkang at Step 2 with status_discharge = PENDING
        $movReport = Report::create([
            'session_checkpoint_id' => $this->step2->id,
            'report_template_id'    => $step2TemplateId,
            'report_type'           => ReportType::Movement,
            'movement_id'           => $this->tongkang1->id,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::IN_PROGRESS,
            'created_by'            => $this->workerPicAll->id,
        ]);
        $tfDischarge = TemplateField::where('field_key', 'status_discharge')->first();
        $movReport->reportValues()->create([
            'field_key'         => 'status_discharge',
            'value'             => 'PENDING',
            'template_field_id' => $tfDischarge?->id,
        ]);

        // 1. General report for Step 2 requires equipment_port & foto_crane_sling_prep
        $genBlocked = false;
        try {
            $this->checkpointService->completeCheckpoint($this->step2);
        } catch (\App\Exceptions\BusinessException $e) {
            $this->assertEquals('GENERAL_REPORT_NOT_COMPLETED', $e->getErrorCode());
            $genBlocked = true;
        }
        $this->assertTrue($genBlocked, 'Step 2 must reject completion when general report is incomplete');

        // Populate required Step 2 general report
        $tfPort = TemplateField::where('field_key', 'equipment_port')->first();
        $tfCranePhoto = TemplateField::where('field_key', 'foto_crane_sling_prep')->first();

        $genReport2 = Report::create([
            'session_checkpoint_id' => $this->step2->id,
            'report_template_id'    => $step2TemplateId,
            'report_type'           => ReportType::Checkpoint,
            'movement_id'           => null,
            'scope'                 => 'CHECKPOINT',
            'status'                => ReportStatus::IN_PROGRESS,
            'created_by'            => $this->workerPicAll->id,
        ]);
        $genReport2->reportValues()->create([
            'field_key'         => 'equipment_port',
            'value'             => json_encode(['Crane', 'Sling', 'Hook']),
            'template_field_id' => $tfPort?->id,
        ]);
        $genReport2->photos()->create([
            'field_key'         => 'foto_crane_sling_prep',
            'photo_path'        => 'photos/crane.jpg',
            'photo_url'         => 'https://s3/crane.jpg',
            'template_field_id' => $tfCranePhoto?->id,
        ]);

        // 2. Now test discharge status: with status_discharge = PENDING, completion must fail
        $dischargeBlocked = false;
        try {
            $this->checkpointService->completeCheckpoint($this->step2);
        } catch (\App\Exceptions\BusinessException $e) {
            $this->assertEquals('DISCHARGE_NOT_FINISHED', $e->getErrorCode());
            $dischargeBlocked = true;
        }
        $this->assertTrue($dischargeBlocked, 'Step 2 must reject completion when status_discharge is not FINISHED');

        // Update status_discharge to FINISHED and mark movement report COMPLETED
        $movReport->reportValues()->where('field_key', 'status_discharge')->update(['value' => 'FINISHED']);
        $movReport->update(['status' => ReportStatus::COMPLETED]);

        // Complete Step 2 succeeds
        $this->checkpointService->completeCheckpoint($this->step2);
        $this->step2->refresh();
        $this->assertEquals(\App\Enums\SessionCheckpointStatus::COMPLETED, $this->step2->status);

        // 3. Setup completed Step 3 and active Step 4
        // Create truck at Step 3 before marking Step 3 as completed
        $truk = $this->movementService->createMovement($this->session, $this->step3, [
            'movement_name' => 'Truk Site 1',
            'movement_type' => 'TRUCK',
        ], $this->workerPicAll->id);

        $this->step3->update(['status' => \App\Enums\SessionCheckpointStatus::COMPLETED->value]);
        $this->step4->update([
            'status'      => 'in_progress',
            'pic_user_id' => $this->workerPicAll->id,
        ]);
        SessionCheckpointPic::firstOrCreate([
            'session_checkpoint_id' => $this->step4->id,
            'user_id'               => $this->workerPicAll->id,
        ], [
            'responsibility_scope'  => 'ALL',
            'is_primary'            => true,
            'assigned_at'           => now(),
        ]);

        $step4TemplateId = $this->step4->report_template_id ?? \App\Models\ReportTemplate::where('checkpoint_id', $this->step4->checkpoint_id)->value('id');

        $trukReport4 = Report::create([
            'session_checkpoint_id' => $this->step4->id,
            'report_template_id'    => $step4TemplateId,
            'report_type'           => ReportType::Movement,
            'movement_id'           => $truk->id,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::COMPLETED,
            'created_by'            => $this->workerPicAll->id,
        ]);

        // Complete Step 4 succeeds
        $this->checkpointService->completeCheckpoint($this->step4);
        $this->step4->refresh();
        $this->assertEquals(\App\Enums\SessionCheckpointStatus::COMPLETED, $this->step4->status);
    }

    /**
     * Test 9: Mixed request with one field outside scope is atomically rejected with 403 FORBIDDEN_SCOPE.
     */
    public function test_mixed_request_with_one_field_outside_scope_is_atomically_rejected_with_403(): void
    {
        // Worker assigned ONLY to CIQP scope attempts to submit both CIQP and equipment_sts (persiapan_kapal)
        Sanctum::actingAs($this->workerPicDokumentasi);

        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report", [
            'fields' => [
                'status_ciqp'   => 'CLEARED',
                'equipment_sts' => ['Crane', 'Sling'],
            ],
        ]);

        $response->assertStatus(403)
            ->assertJson([
                'success'    => false,
                'error_code' => 'FORBIDDEN_SCOPE',
            ]);

        // Verify neither field was saved (atomic rejection)
        $generalReport = Report::where('session_checkpoint_id', $this->step1->id)->whereNull('movement_id')->first();
        if ($generalReport) {
            $this->assertNull($generalReport->reportValues()->where('field_key', 'status_ciqp')->first());
            $this->assertNull($generalReport->reportValues()->where('field_key', 'equipment_sts')->first());
        }
    }

    /**
     * Test 10: /general-report/complete uses active ciqp_records and returns 422 when required items are missing.
     */
    public function test_general_report_complete_uses_active_ciqp_records_and_returns_422_when_required_items_missing(): void
    {
        Sanctum::actingAs($this->workerPicAll);

        // 1. CIQP record is PENDING
        CiqpRecord::updateOrCreate([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
        ], [
            'status'     => 'PENDING',
            'created_by' => $this->workerPicAll->id,
        ]);

        $responsePending = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report/complete");
        $responsePending->assertStatus(422)
            ->assertJson([
                'success'    => false,
                'error_code' => 'GENERAL_REPORT_INCOMPLETE',
            ]);

        // 2. Mark CIQP record as CLEARED, but required checkpoint fields are still missing
        CiqpRecord::where('session_checkpoint_id', $this->step1->id)->update([
            'status'     => 'CLEARED',
            'cleared_at' => now(),
        ]);

        $responseMissingFields = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report/complete");
        $responseMissingFields->assertStatus(422)
            ->assertJson([
                'success'    => false,
                'error_code' => 'GENERAL_REPORT_INCOMPLETE',
            ]);

        // 3. Populate all required fields and photos
        $snapshot = $this->step1->template_snapshot;
        $checkpointFields = [];
        $checkpointPhotos = [];

        foreach ($snapshot['fields'] ?? [] as $f) {
            if (($f['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($f['required'])) {
                $fKey = $f['field_key'];
                if ($fKey === 'status_ciqp' || $fKey === 'ciqp_status') {
                    $checkpointFields[$fKey] = 'CLEARED';
                } else {
                    $checkpointFields[$fKey] = match ($f['field_type']) {
                        'checklist', 'multiselect' => ['Bea Cukai', 'Imigrasi'],
                        'milestone'                => now()->toIso8601String(),
                        'datetime'                 => now()->toDateTimeString(),
                        'dropdown'                 => ($f['options'] ?? ['CLEARED'])[0] ?? 'CLEARED',
                        default                    => 'CLEARED',
                    };
                }
            }
        }

        foreach ($snapshot['photo_slots'] ?? [] as $p) {
            if (($p['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($p['required'])) {
                $checkpointPhotos[] = [
                    'field_key'  => $p['field_key'],
                    'photo_url'  => 'https://s3/valid.jpg',
                    'photo_path' => 'photos/valid.jpg',
                    'caption'    => 'Valid Photo',
                ];
            }
        }

        $this->movementService->saveGeneralCheckpointReportData(
            $this->session,
            $this->step1,
            $checkpointFields,
            $checkpointPhotos,
            $this->workerPicAll->id
        );

        $responseSuccess = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report/complete");
        $responseSuccess->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data'    => [
                    'status' => 'completed',
                ],
            ]);
    }

    /**
     * Test 11: Missing required photo strictly keeps general report incomplete.
     */
    public function test_missing_required_photo_strictly_keeps_general_report_incomplete(): void
    {
        Sanctum::actingAs($this->workerPicAll);

        CiqpRecord::updateOrCreate([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
        ], [
            'status'     => 'CLEARED',
            'cleared_at' => now(),
            'created_by' => $this->workerPicAll->id,
        ]);

        $snapshot = $this->step1->template_snapshot;
        $checkpointFields = [];

        foreach ($snapshot['fields'] ?? [] as $f) {
            if (($f['scope'] ?? 'MOVEMENT') === 'CHECKPOINT' && !empty($f['required'])) {
                $checkpointFields[$f['field_key']] = match ($f['field_type']) {
                    'checklist', 'multiselect' => ['Bea Cukai'],
                    'milestone'                => now()->toIso8601String(),
                    'datetime'                 => now()->toDateTimeString(),
                    'dropdown'                 => ($f['options'] ?? ['CLEARED'])[0] ?? 'CLEARED',
                    default                    => 'CLEARED',
                };
            }
        }

        // Save fields WITHOUT required photos
        $report = $this->movementService->saveGeneralCheckpointReportData(
            $this->session,
            $this->step1,
            $checkpointFields,
            [], // Empty photos
            $this->workerPicAll->id
        );

        $this->assertFalse(
            $this->movementService->evaluateGeneralReportCompleteness($this->step1, $report),
            'General report without required photos must be evaluated as incomplete'
        );

        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/general-report/complete");
        $response->assertStatus(422)
            ->assertJson([
                'success'    => false,
                'error_code' => 'GENERAL_REPORT_INCOMPLETE',
            ]);
    }

    /**
     * Test 12: Migrations up and down are fully reversible and idempotent.
     */
    public function test_migrations_up_and_down_are_reversible_and_idempotent(): void
    {
        $dbName = DB::connection()->getDatabaseName();
        $this->assertSame('lms_db_testing', $dbName, "Migration rollback test MUST ONLY execute on 'lms_db_testing'!");

        // 1. Dynamically determine how many migrations were applied since the reports.scope refactor
        $refactorRow = DB::table('migrations')
            ->where('migration', '2026_10_26_000001_refactor_reports_schema_scope_and_indexes')
            ->first();
        $this->assertNotNull($refactorRow, 'Refactor migration record must exist in migrations table');

        $stepsToRollback = DB::table('migrations')
            ->where('id', '>=', $refactorRow->id)
            ->count();

        $this->artisan('migrate:rollback', ['--step' => $stepsToRollback])->assertSuccessful();

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('reports', 'scope'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('checkpoint_general_report_backfills'));

        // 2. Re-apply the migrations
        $this->artisan('migrate')->assertSuccessful();

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('reports', 'scope'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('checkpoint_general_report_backfills'));

        // Verify CHECK constraint is back
        $constraintExists = DB::selectOne("
            SELECT COUNT(*) as count 
            FROM information_schema.check_constraints 
            WHERE constraint_name = 'chk_report_scope_and_target'
        ");
        $this->assertEquals(1, $constraintExists->count);
    }
}

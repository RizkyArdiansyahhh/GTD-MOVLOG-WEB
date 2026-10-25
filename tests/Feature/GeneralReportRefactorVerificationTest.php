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

        // 1. Submit movement report with both movement fields (status_bongkar) and checkpoint fields (status_ciqp)
        $response = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report", [
            'fields' => [
                'status_bongkar' => 'FINISHED',
                'status_ciqp'    => 'CLEARED',
            ],
        ]);

        $response->assertStatus(200);

        // Movement report should have status_bongkar
        $movementReport = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $this->tongkang1->id)
            ->first();
        $this->assertNotNull($movementReport);
        $this->assertEquals('FINISHED', $movementReport->reportValues()->where('field_key', 'status_bongkar')->value('value'));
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
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Movement;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ModularReportAndMultiPicTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $leadPic;
    private User $lashingPic;
    private User $ciqpPic;
    private User $unassignedWorker;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private Movement $tongkang;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Trans Logistik Maritim',
            'pic_name'     => 'Budi Logistik',
            'email'        => 'budi@transmaritim.com',
            'phone'        => '081122334455',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->leadPic = User::factory()->create(['status' => UserStatus::Active->value, 'name' => 'Lead PIC']);
        $this->leadPic->assignRole(UserRole::FieldWorker->value);

        $this->lashingPic = User::factory()->create(['status' => UserStatus::Active->value, 'name' => 'PIC Lashing']);
        $this->lashingPic->assignRole(UserRole::FieldWorker->value);

        $this->ciqpPic = User::factory()->create(['status' => UserStatus::Active->value, 'name' => 'PIC CIQP']);
        $this->ciqpPic->assignRole(UserRole::FieldWorker->value);

        $this->unassignedWorker = User::factory()->create(['status' => UserStatus::Active->value, 'name' => 'Other Worker']);
        $this->unassignedWorker->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-MODULAR-001',
            'cargo_name'     => 'Nickel Ore Bulk',
            'total_quantity' => 10000,
            'unit'           => 'ton',
            'status'         => ShippingSessionStatus::PENDING,
        ]);

        $checkpointService = app(SessionCheckpointService::class);
        $checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->leadPic->id,
        ]);

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        // Assign additional PICs with specific scopes
        $checkpointService->assignCheckpoint($this->step1, $this->lashingPic->id, 'lashing', isPrimary: false);
        $checkpointService->assignCheckpoint($this->step1, $this->ciqpPic->id, 'ciqp', isPrimary: false);

        $barge = \App\Models\Barge::create([
            'name' => 'TB. Nusantara 01',
            'capacity_ton' => 5000,
            'status' => 'active',
        ]);
        $movementService = app(MovementService::class);
        $this->tongkang = $movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id'      => $barge->id,
                'movement_name' => 'TB. Nusantara 01',
                'movement_type' => MovementType::LOADING,
            ],
            (string) $this->superAdmin->id
        );

        \App\Models\CiqpRecord::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $this->tongkang->id)
            ->update([
                'status'     => 'CLEARED',
                'cleared_at' => now(),
            ]);
    }

    public function test_template_snapshot_contains_modular_actions(): void
    {
        $snapshot = $this->step1->template_snapshot;
        $this->assertNotNull($snapshot);
        $this->assertArrayHasKey('actions', $snapshot);
        $this->assertNotEmpty($snapshot['actions']);

        $actionKeys = collect($snapshot['actions'])->pluck('key')->all();
        $this->assertTrue(in_array('bongkar_mv', $actionKeys, true) || in_array('persiapan_kapal', $actionKeys, true) || in_array('operational', $actionKeys, true));
        $this->assertContains('ciqp', $actionKeys);
        $this->assertContains('lashing', $actionKeys);
    }

    public function test_multi_pic_assignment_stored_with_responsibility_scope(): void
    {
        $pics = SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)->get();
        $this->assertCount(3, $pics);

        $lead = $pics->firstWhere('user_id', $this->leadPic->id);
        $this->assertTrue($lead->is_primary);
        $this->assertEquals('ALL', $lead->responsibility_scope);

        $lashing = $pics->firstWhere('user_id', $this->lashingPic->id);
        $this->assertFalse($lashing->is_primary);
        $this->assertEquals('lashing', $lashing->responsibility_scope);

        $ciqp = $pics->firstWhere('user_id', $this->ciqpPic->id);
        $this->assertFalse($ciqp->is_primary);
        $this->assertEquals('ciqp', $ciqp->responsibility_scope);
    }

    public function test_multi_photo_upload_and_idempotency(): void
    {
        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/photos";

        $file1 = UploadedFile::fake()->image('lashing1.jpg', 600, 400);
        $file2 = UploadedFile::fake()->image('lashing2.jpg', 600, 400);

        $clientEventId1 = 'evt_photo_lashing_001';
        $clientEventId2 = 'evt_photo_lashing_002';

        // Upload photo 1
        $res1 = $this->actingAs($this->lashingPic)->postJson($url, [
            'photo'           => $file1,
            'field_key'       => 'foto_lashing_tongkang',
            'action_key'      => 'lashing',
            'client_event_id' => $clientEventId1,
            'caption'         => 'Sisi Kiri',
        ]);
        $res1->assertStatus(201);
        $photo1Id = $res1->json('data.id');

        // Upload photo 2 to the same slot (multi-photo collection, does not overwrite!)
        $res2 = $this->actingAs($this->lashingPic)->postJson($url, [
            'photo'           => $file2,
            'field_key'       => 'foto_lashing_tongkang',
            'action_key'      => 'lashing',
            'client_event_id' => $clientEventId2,
            'caption'         => 'Sisi Kanan',
        ]);
        $res2->assertStatus(201);
        $photo2Id = $res2->json('data.id');

        $this->assertNotEquals($photo1Id, $photo2Id);

        // Retry photo 1 with same client_event_id -> idempotent (returns existing without duplicate)
        $resRetry = $this->actingAs($this->lashingPic)->postJson($url, [
            'photo'           => $file1,
            'field_key'       => 'foto_lashing_tongkang',
            'action_key'      => 'lashing',
            'client_event_id' => $clientEventId1,
        ]);
        $resRetry->assertStatus(201);
        $this->assertEquals($photo1Id, $resRetry->json('data.id'));

        // Verify report has both photos in the slot
        $photosInDb = ReportPhoto::where('field_key', 'foto_lashing_tongkang')->get();
        $this->assertCount(2, $photosInDb);
    }

    public function test_report_resource_exposes_structured_actions_and_pics(): void
    {
        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";

        $res = $this->actingAs($this->leadPic)->getJson($url);
        $res->assertStatus(200);

        $data = $res->json('data');
        $this->assertArrayHasKey('actions', $data);
        $this->assertArrayHasKey('pics', $data);

        // Verify pics array
        $this->assertCount(3, $data['pics']);
        $leadPicData = collect($data['pics'])->firstWhere('user_id', $this->leadPic->id);
        $this->assertTrue($leadPicData['is_primary']);
        $this->assertEquals('ALL', $leadPicData['responsibility_scope']);
    }

    public function test_scoped_pic_cannot_complete_report_only_primary_pic_can(): void
    {
        $completeUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/complete";

        // Secondary scoped PIC (lashing) cannot complete report
        $res = $this->actingAs($this->lashingPic)->postJson($completeUrl);
        $res->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Hanya Petugas PIC Utama yang berwenang menyelesaikan seluruh laporan armada.',
            ]);

        // Secondary non-primary PIC with scope ALL also cannot complete report
        $secondaryAllPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $secondaryAllPic->assignRole(UserRole::FieldWorker->value);
        app(SessionCheckpointService::class)->assignCheckpoint($this->step1, $secondaryAllPic->id, 'ALL', false);

        $resAll = $this->actingAs($secondaryAllPic)->postJson($completeUrl);
        $resAll->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Hanya Petugas PIC Utama yang berwenang menyelesaikan seluruh laporan armada.',
            ]);
    }

    public function test_inactive_user_cannot_be_assigned_as_pic(): void
    {
        $inactiveUser = User::factory()->create([
            'status' => UserStatus::Inactive->value,
        ]);
        $inactiveUser->assignRole(UserRole::FieldWorker->value);

        $checkpointService = app(SessionCheckpointService::class);

        $this->expectException(\App\Exceptions\BusinessException::class);
        $this->expectExceptionMessage('Petugas PIC tidak ditemukan atau akun sedang tidak aktif.');

        $checkpointService->assignCheckpoint($this->step1, $inactiveUser->id, 'ALL', false);
    }

    public function test_new_primary_pic_unsets_previous_primary_flag(): void
    {
        $checkpointService = app(SessionCheckpointService::class);
        $newPrimary = User::factory()->create(['status' => UserStatus::Active->value]);
        $newPrimary->assignRole(UserRole::FieldWorker->value);

        $checkpointService->assignCheckpoint($this->step1, $newPrimary->id, 'ALL', true);

        // Previous leadPic must now have is_primary = false
        $oldAssignment = SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)
            ->where('user_id', $this->leadPic->id)
            ->first();
        $this->assertFalse($oldAssignment->is_primary);

        // New assignment has is_primary = true
        $newAssignment = SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)
            ->where('user_id', $newPrimary->id)
            ->first();
        $this->assertTrue($newAssignment->is_primary);

        // Checkpoint header updated
        $this->assertEquals($newPrimary->id, $this->step1->fresh()->pic_user_id);
    }

    public function test_cancelled_movement_rejects_all_mutations(): void
    {
        $this->tongkang->update(['status' => MovementStatus::CANCELLED]);

        // 1. Rename rejected
        $updateUrl = "/api/v1/sessions/{$this->session->id}/movements/{$this->tongkang->id}";
        $this->actingAs($this->leadPic)->putJson($updateUrl, [
            'movement_name' => 'Tongkang Renamed',
        ])->assertStatus(422);

        // 2. Report saving rejected
        $reportUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";
        $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'fields' => ['status_tongkang' => 'Standby'],
        ])->assertStatus(422);

        // 3. Photo upload rejected
        $file = UploadedFile::fake()->image('test.jpg');
        $photoUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/photos";
        $this->actingAs($this->leadPic)->postJson($photoUrl, [
            'photo'     => $file,
            'field_key' => 'foto_tongkang',
        ])->assertStatus(422);

        // 4. Delete rejected
        $this->actingAs($this->leadPic)->deleteJson($updateUrl)->assertStatus(422);
    }

    public function test_quantity_and_notes_persistence_and_exposure(): void
    {
        // 1. Update movement with allocated_quantity
        $movUrl = "/api/v1/sessions/{$this->session->id}/movements/{$this->tongkang->id}";
        $resMov = $this->actingAs($this->leadPic)->putJson($movUrl, [
            'movement_name'      => 'Tongkang Oceanic 01 Updated',
            'allocated_quantity' => 1250.50,
        ]);
        $resMov->assertStatus(200)
            ->assertJsonPath('data.allocated_quantity', 1250.50);

        // 2. Save report with moved_quantity and description
        $reportUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";
        $resRep = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'moved_quantity' => 1200.25,
            'description'    => 'Muatan tongkang selesai dimuat sebagian.',
        ]);
        $resRep->assertStatus(200)
            ->assertJsonPath('data.moved_quantity', 1200.25)
            ->assertJsonPath('data.description', 'Muatan tongkang selesai dimuat sebagian.');
    }

    public function test_pic_cannot_edit_report_of_different_checkpoint_by_tampering_id(): void
    {
        // Step 2 in same session
        $step2 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 2))
            ->firstOrFail();

        // PIC Lashing is ONLY assigned to Step 1, tries to submit report for Step 2
        $tamperedUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$step2->id}/movements/{$this->tongkang->id}/report";

        $res = $this->actingAs($this->lashingPic)->postJson($tamperedUrl, [
            'action_key' => 'lashing',
            'fields'     => ['status' => 'OK'],
        ]);

        $res->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Anda bukan petugas PIC yang ditugaskan pada tahap checkpoint ini.',
            ]);
    }

    public function test_photo_authorization_scope_enforcement_on_upload_and_delete(): void
    {
        $photoUploadUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/photos";
        $file = UploadedFile::fake()->image('test.jpg');

        // 1. Unassigned worker attempts to upload photo -> 403 Forbidden
        $resUploadUnauthorized = $this->actingAs($this->unassignedWorker)->postJson($photoUploadUrl, [
            'photo'      => $file,
            'field_key'  => 'foto_ciqp_approval',
            'action_key' => 'ciqp',
        ]);
        $resUploadUnauthorized->assertStatus(403);

        // 2. PIC CIQP (assigned PIC) uploads ciqp approval photo -> 201 Created
        $resUploadAuthorized = $this->actingAs($this->ciqpPic)->postJson($photoUploadUrl, [
            'photo'      => $file,
            'field_key'  => 'foto_ciqp_approval',
            'action_key' => 'ciqp',
        ]);
        $resUploadAuthorized->assertStatus(201);
        $photoId = $resUploadAuthorized->json('data.id');

        // 3. Unassigned worker attempts to delete photo -> 403 Forbidden
        $deleteUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/photos/{$photoId}";
        $resDeleteUnauthorized = $this->actingAs($this->unassignedWorker)->deleteJson($deleteUrl);
        $resDeleteUnauthorized->assertStatus(403);

        // 4. Out-of-scope PIC (PIC Lashing) cannot delete CIQP photo -> 403 Forbidden
        $resDeleteWrongScope = $this->actingAs($this->lashingPic)->deleteJson($deleteUrl);
        $resDeleteWrongScope->assertStatus(403);

        // 5. In-scope PIC (PIC CIQP) can delete CIQP photo -> 200 OK
        $resDeleteAuthorized = $this->actingAs($this->ciqpPic)->deleteJson($deleteUrl);
        $resDeleteAuthorized->assertStatus(200);
    }

    public function test_discharge_progress_authorization_enforced(): void
    {
        $progressUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/discharge-progress";

        // Unassigned worker attempts to record discharge progress -> 403 Forbidden
        $resUnauthorized = $this->actingAs($this->unassignedWorker)->postJson($progressUrl, [
            'quantity' => 150.0,
            'notes'    => 'Unauthorized log attempt',
        ]);
        $resUnauthorized->assertStatus(403)
            ->assertJson([
                'success' => false,
            ]);

        // Out-of-scope PIC (PIC Lashing) cannot record operational discharge progress -> 403 Forbidden
        $resLashing = $this->actingAs($this->lashingPic)->postJson($progressUrl, [
            'quantity' => 75.0,
            'notes'    => 'Out of scope PIC log',
        ]);
        $resLashing->assertStatus(403);

        // Lead PIC (ALL / primary) records discharge progress -> 201 Created
        $resAuthorized = $this->actingAs($this->leadPic)->postJson($progressUrl, [
            'quantity' => 150.0,
            'notes'    => 'Lead PIC authorized log',
        ]);
        $resAuthorized->assertStatus(201)
            ->assertJsonPath('data.log.quantity', 150);
    }

    public function test_duplicate_pic_assignment_rejected_by_database_constraint(): void
    {
        $checkpointService = app(SessionCheckpointService::class);
        $worker = User::factory()->create(['status' => UserStatus::Active->value]);
        $worker->assignRole(UserRole::FieldWorker->value);

        // 1. Initial assignment
        $checkpointService->assignCheckpoint($this->step1, $worker->id, 'lashing', isPrimary: false);
        $this->assertEquals(1, SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)->where('user_id', $worker->id)->count());

        // 2. Re-assignment for same user updates scope cleanly without duplicating rows
        $checkpointService->assignCheckpoint($this->step1, $worker->id, 'ciqp', isPrimary: false);
        $this->assertEquals(1, SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)->where('user_id', $worker->id)->count());
        $this->assertEquals('ciqp', SessionCheckpointPic::where('session_checkpoint_id', $this->step1->id)->where('user_id', $worker->id)->first()->responsibility_scope);

        // 3. Raw database insert bypassing service triggers unique constraint violation
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('session_checkpoint_pics')->insert([
            'id'                    => (string) \Illuminate\Support\Str::ulid(),
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $worker->id,
            'responsibility_scope'  => 'duplicate_attempt',
            'is_primary'            => false,
            'assigned_at'           => now(),
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);
    }

    public function test_secondary_all_scope_pic_can_edit_modules_but_cannot_complete_report(): void
    {
        $secondaryWorker = User::factory()->create(['status' => UserStatus::Active->value]);
        $secondaryWorker->assignRole(UserRole::FieldWorker->value);

        $checkpointService = app(SessionCheckpointService::class);
        $checkpointService->assignCheckpoint($this->step1, $secondaryWorker->id, 'ALL', isPrimary: false);

        $reportUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";
        $completeUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report/complete";

        // Secondary PIC with scope ALL can edit CIQP module
        $resCiqp = $this->actingAs($secondaryWorker)->postJson($reportUrl, [
            'action_key' => 'ciqp',
            'fields'     => ['ciqp_status' => 'CLEARED'],
        ]);
        $resCiqp->assertStatus(200);

        // Secondary PIC with scope ALL can edit Lashing module
        $resLashing = $this->actingAs($secondaryWorker)->postJson($reportUrl, [
            'action_key' => 'lashing',
            'fields'     => ['nama_tongkang' => 'Tongkang Oceanic 01'],
        ]);
        $resLashing->assertStatus(200);

        // Secondary PIC with scope ALL cannot complete the report
        $resComplete = $this->actingAs($secondaryWorker)->postJson($completeUrl);
        $resComplete->assertStatus(403)
            ->assertJson([
                'success' => false,
                'message' => 'Hanya Petugas PIC Utama yang berwenang menyelesaikan seluruh laporan armada.',
            ]);
    }

    public function test_negative_moved_quantity_rejected_at_domain_service_level(): void
    {
        $movementService = app(MovementService::class);

        $this->expectException(\App\Exceptions\BusinessException::class);
        $this->expectExceptionMessage('Kuantitas kargo (moved_quantity) tidak boleh bernilai negatif.');

        $movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->tongkang,
            [],
            [],
            (string) $this->superAdmin->id,
            null,
            null,
            null,
            -50.0
        );
    }
}




<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class OptimisticConcurrencyControlTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $workerPicA;
    private User $workerPicB;
    private User $unauthorizedWorker;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private Barge $defaultBarge;
    private MovementService $movementService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RoleSeeder::class);
        $this->seed(\Database\Seeders\CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->movementService = app(MovementService::class);

        $customer = Customer::create([
            'company_name' => 'PT Concurrency Nickel',
            'pic_name'     => 'Budi OCC',
            'email'        => 'budi@concurrency.test',
            'phone'        => '081122334455',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->workerPicA = User::factory()->create(['name' => 'Worker A', 'status' => UserStatus::Active->value]);
        $this->workerPicA->assignRole(UserRole::FieldWorker->value);

        $this->workerPicB = User::factory()->create(['name' => 'Worker B', 'status' => UserStatus::Active->value]);
        $this->workerPicB->assignRole(UserRole::FieldWorker->value);

        $this->unauthorizedWorker = User::factory()->create(['name' => 'Unauthorized Worker', 'status' => UserStatus::Active->value]);
        $this->unauthorizedWorker->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'TRK-OCC-001',
            'cargo_name'     => 'Nikel Ore',
            'total_quantity' => 5000,
            'unit'           => 'MT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $checkpointService = app(SessionCheckpointService::class);
        $checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->workerPicA->id,
        ]);

        $checkpoints = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->values();

        $this->step1 = $checkpoints[0];
        $this->step1->update([
            'pic_user_id' => $this->workerPicA->id,
            'status'      => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        // Assign Worker B as secondary PIC with ALL scope to test multi-client concurrent editing
        \App\Models\SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'              => $this->workerPicB->id,
            'responsibility_scope' => 'ALL',
            'is_primary'           => false,
        ]);

        $this->defaultBarge = Barge::create([
            'name'         => 'Tongkang OCC 01',
            'capacity_ton' => 5000,
            'status'       => 'active',
        ]);
    }

    private function createMovement(): Movement
    {
        $movement = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang OCC Alpha'],
            (string) $this->superAdmin->id
        );

        \App\Models\CiqpRecord::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->update(['status' => 'CLEARED', 'cleared_at' => now()]);

        return $movement;
    }

    /**
     * SCENARIOS 1-5: Two clients read same version, Client A saves -> version increments.
     * Client B attempts update with stale version -> receives 409 VERSION_CONFLICT.
     * Client A's values remain untampered.
     */
    public function test_concurrent_edit_conflict_detection_and_value_preservation(): void
    {
        $movement = $this->createMovement();

        // 1. Both clients read report at initial state (version 1)
        $readRes = $this->actingAs($this->workerPicA, 'sanctum')->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report"
        );
        $readRes->assertStatus(200);
        $initialVersion = $readRes->json('data.version');
        $this->assertSame(1, $initialVersion);

        // 2. Client A saves edit with base_version: 1
        $resA = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => [
                    'nama_tongkang' => 'Tongkang Oceanic Update A',
                ],
                'description'  => 'Catatan dari Worker A',
            ]
        );
        $resA->assertStatus(200);
        $newVersion = $resA->json('data.version');
        $this->assertSame(2, $newVersion); // Version only incremented once

        // 3. Client B attempts to save edit with stale base_version: 1
        $resB = $this->actingAs($this->workerPicB, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => [
                    'nama_tongkang' => 'Tongkang Stale Overwrite B',
                ],
                'description'  => 'Catatan dari Worker B yang terlambat',
            ]
        );

        // Client B must be rejected with HTTP 409 and structured conflict details
        $resB->assertStatus(409);
        $resB->assertJson([
            'success'        => false,
            'error_code'     => 'VERSION_CONFLICT',
            'server_version' => 2,
        ]);
        $this->assertSame([], $resB->json('conflicting_fields'));

        // 4. Client A's data was NOT overwritten
        $verifyRes = $this->actingAs($this->workerPicA, 'sanctum')->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report"
        );
        $this->assertSame(2, $verifyRes->json('data.version'));
        $this->assertSame('Tongkang Oceanic Update A', $verifyRes->json('data.values.nama_tongkang'));
        $this->assertSame('Catatan dari Worker A', $verifyRes->json('data.description'));
    }

    /**
     * SCENARIO 6: Failed validation does NOT increment report version
     */
    public function test_validation_failure_does_not_increment_version(): void
    {
        $movement = $this->createMovement();

        // Save valid initial draft (v1 -> v2)
        $res1 = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang Initial'],
            ]
        );
        $res1->assertStatus(200);
        $this->assertSame(2, $res1->json('data.version'));

        // Attempt invalid event toggle confirmation without GPS coordinates -> triggers 422
        $resInvalid = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 2,
                'fields'       => [
                    'anchorage_arrival' => true, // Missing latitude & longitude
                ],
            ]
        );
        $resInvalid->assertStatus(422);

        // Version MUST remain 2
        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $this->assertSame(2, $report->version);
    }

    /**
     * SCENARIO 7: Completed report is immutable; returns REPORT_ALREADY_COMPLETED instead of VERSION_CONFLICT
     */
    public function test_completed_report_returns_report_already_completed_not_version_conflict(): void
    {
        $movement = $this->createMovement();

        // Complete the report
        $this->populateAndCompleteReport($movement);

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $completedVersion = $report->version;

        // Attempt edit with wrong version -> MUST return REPORT_ALREADY_COMPLETED
        $resEdit = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 999, // Stale version
                'fields'       => ['nama_tongkang' => 'Tongkang Mutation Attempt'],
            ]
        );
        $resEdit->assertStatus(422);
        $resEdit->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');

        // Attempt complete again with wrong version -> MUST return REPORT_ALREADY_COMPLETED
        $resComplete = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/complete",
            [
                'base_version' => 999,
            ]
        );
        $resComplete->assertStatus(422);
        $resComplete->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');
    }

    /**
     * SCENARIO 8: Permission checks take precedence over OCC
     */
    public function test_unauthorized_worker_is_rejected_with_403_before_version_check(): void
    {
        $movement = $this->createMovement();

        $res = $this->actingAs($this->unauthorizedWorker, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Hacked Name'],
            ]
        );
        $res->assertStatus(403);
    }

    /**
     * SCENARIO 9: Same idempotency key retry replays success and does NOT increment version twice
     */
    public function test_idempotent_retry_does_not_double_increment_version(): void
    {
        $movement = $this->createMovement();
        $idempotencyKey = (string) Str::uuid();

        // 1st request
        $res1 = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang Idempotent OCC'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $res1->assertStatus(200);
        $this->assertSame(2, $res1->json('data.version'));

        // 2nd request: identical retry with same key
        $res2 = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang Idempotent OCC'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $res2->assertStatus(200);
        $res2->assertHeader('X-Cache', 'HIT-IDEMPOTENT');
        $this->assertSame(2, $res2->json('data.version'));

        // Ensure database report version is exactly 2, not 3
        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $this->assertSame(2, $report->version);
    }

    /**
     * SCENARIO 10: OCC on Report Completion
     */
    public function test_report_completion_with_stale_base_version_rejected(): void
    {
        $movement = $this->createMovement();

        // Populate valid data (v1 -> v2)
        $this->populateValidReportData($movement, 1);

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $this->assertSame(3, $report->version);

        // Attempt completion with stale base_version: 1 -> 409
        $resConflict = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/complete",
            [
                'base_version' => 1,
            ]
        );
        $resConflict->assertStatus(409);
        $resConflict->assertJsonPath('error_code', 'VERSION_CONFLICT');

        // Completion with correct base_version: 3 -> succeeds and increments to 4
        $resSuccess = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/complete",
            [
                'base_version' => 3,
            ]
        );
        $resSuccess->assertStatus(200);
        $this->assertSame(4, $resSuccess->json('data.version'));
        $this->assertSame(ReportStatus::COMPLETED->value, $resSuccess->json('data.status'));
    }

    /**
     * SCENARIO: Legacy client without base_version is allowed (temporary backwards compatibility)
     */
    public function test_legacy_client_without_base_version_succeeds_and_increments_version(): void
    {
        $movement = $this->createMovement();

        $res = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'fields' => ['nama_tongkang' => 'Tongkang Legacy Client'],
            ]
        );
        $res->assertStatus(200);
        $this->assertSame(2, $res->json('data.version'));
    }

    /**
     * AUDIT REGRESSION: Retry after DB commit succeeded but Redis response cache was lost.
     * Retrying with the same idempotency key and original base_version returns 409 VERSION_CONFLICT,
     * without duplicating mutations or corrupting data.
     */
    public function test_retry_after_commit_succeeded_but_cache_lost_returns_version_conflict_without_data_corruption(): void
    {
        $movement = $this->createMovement();
        $idempotencyKey = (string) Str::uuid();

        // 1. Initial mutation succeeds (v1 -> v2)
        $res1 = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang First Commit'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $res1->assertStatus(200);
        $this->assertSame(2, $res1->json('data.version'));

        // 2. Simulate Redis cache eviction / lost response
        Cache::store(config('idempotency.store', 'redis'))->flush();

        // 3. Client retries with the SAME key and same payload (base_version: 1)
        $resRetry = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang First Commit'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );

        // Server detects that current DB version (2) != base_version (1) -> rejects with 409
        $resRetry->assertStatus(409);
        $resRetry->assertJsonPath('error_code', 'VERSION_CONFLICT');
        $resRetry->assertJsonPath('server_version', 2);

        // Verify version in database remains 2 and first commit data is preserved
        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $this->assertSame(2, $report->version);
    }

    /**
     * AUDIT REGRESSION: Retry completion after completion succeeded but Redis cache was lost.
     * Backend prioritizes REPORT_ALREADY_COMPLETED (422) over VERSION_CONFLICT (409),
     * enabling Flutter OutboxProcessor to authoritatively reconcile outbox status to SUCCESS.
     */
    public function test_retry_completion_after_completion_succeeded_and_cache_lost_returns_report_already_completed(): void
    {
        $movement = $this->createMovement();
        $idempotencyKey = (string) Str::uuid();

        // Populate valid data (v1 -> v2)
        $this->populateValidReportData($movement, 1);

        // Complete report with idempotency key
        $resComplete = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/complete",
            ['base_version' => 3],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $resComplete->assertStatus(200);

        // Simulate Redis cache eviction / network failure on response receipt
        Cache::store(config('idempotency.store', 'redis'))->flush();

        // Client retries complete with the SAME key and base_version 3
        $resRetry = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/complete",
            ['base_version' => 3],
            ['X-Idempotency-Key' => $idempotencyKey]
        );

        // Must return REPORT_ALREADY_COMPLETED (422), NOT 409 VERSION_CONFLICT
        $resRetry->assertStatus(422);
        $resRetry->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');
    }

    /**
     * AUDIT REGRESSION: Photo upload and deletion must be strictly rejected on COMPLETED reports.
     */
    public function test_photo_upload_and_deletion_rejected_on_completed_report(): void
    {
        $movement = $this->createMovement();
        $this->populateAndCompleteReport($movement);

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $this->assertSame(ReportStatus::COMPLETED, $report->status);

        // 1. Photo upload attempt
        \Illuminate\Support\Facades\Storage::fake('public');
        $fakeFile = UploadedFile::fake()->image('test_inspection.jpg');

        $resUpload = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/photos",
            [
                'photo'     => $fakeFile,
                'field_key' => 'foto_sandar_longside',
            ]
        );
        $resUpload->assertStatus(422);
        $resUpload->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');

        // 2. Photo deletion attempt
        $existingPhoto = $report->photos()->firstOrFail();
        $resDelete = $this->actingAs($this->workerPicA, 'sanctum')->deleteJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report/photos/{$existingPhoto->id}"
        );
        $resDelete->assertStatus(422);
        $resDelete->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');
    }

    /**
     * AUDIT REGRESSION: Discharge progress recording rejected on COMPLETED report.
     */
    public function test_discharge_progress_rejected_on_completed_report(): void
    {
        $movement = $this->createMovement();
        $this->populateAndCompleteReport($movement);

        $res = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/discharge-progress",
            [
                'quantity' => 100.5,
                'notes'    => 'Progress after completion',
            ]
        );
        $res->assertStatus(422);
        $res->assertJsonPath('error_code', 'REPORT_ALREADY_COMPLETED');
    }

    /**
     * AUDIT REGRESSION: Replaying a cached successful response is NOT rejected even if base_version
     * has become stale in the database. But same key with different payload is rejected with 409.
     */
    public function test_idempotent_replay_with_stale_base_version_succeeds_and_different_payload_rejected(): void
    {
        $movement = $this->createMovement();
        $idempotencyKey = (string) Str::uuid();

        // 1. Worker A submits with base_version: 1 -> succeeds (v1 -> v2) and cached
        $res1 = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang Replay Test'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $res1->assertStatus(200);
        $this->assertSame(2, $res1->json('data.version'));

        // 2. An independent operation increments the report version to 3
        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();
        $report->increment('version'); // DB version is now 3

        // 3. Replaying the EXACT SAME request (which still has base_version: 1)
        // Must succeed via cache HIT-IDEMPOTENT and NOT trigger VERSION_CONFLICT
        $resReplay = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Tongkang Replay Test'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $resReplay->assertStatus(200);
        $resReplay->assertHeader('X-Cache', 'HIT-IDEMPOTENT');

        // 4. Same key with DIFFERENT payload must be rejected
        $resMismatch = $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => 1,
                'fields'       => ['nama_tongkang' => 'Different Payload Tampering'],
            ],
            ['X-Idempotency-Key' => $idempotencyKey]
        );
        $resMismatch->assertStatus(409);
        $resMismatch->assertJsonPath('error_code', 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH');
    }

    private function populateValidReportData(Movement $movement, int $baseVersion): void
    {
        $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/report",
            [
                'base_version' => $baseVersion,
                'latitude'     => -1.265386,
                'longitude'    => 116.831200,
                'fields'       => [
                    'nama_mv'              => 'MV Oceanic Pioneer',
                    'nama_tongkang'         => 'Tongkang Oceanic 01',
                    'kapasitas_tongkang'    => 5000,
                    'sandar_longside'       => '2026-09-02 08:00:00',
                    'satuan'                => 'TON',
                    'barge_cast_off'        => '2026-09-02 12:00:00',
                ],
            ]
        );

        $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/discharge-progress",
            ['quantity' => 1000, 'unit' => 'TON']
        );
        $this->actingAs($this->workerPicA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$movement->id}/discharge-sessions/finish-bongkar",
            ['action_key' => 'bongkar_mv']
        );

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $movement->id)
            ->firstOrFail();

        // Upload required photos to fulfill snapshot requirements
        \App\Models\ReportPhoto::create([
            'report_id'  => $report->id,
            'field_key'  => 'foto_sandar_longside',
            'action_key' => 'sandar_longside',
            'photo_url'  => 'https://s3/sandar.jpg',
            'taken_at'   => now(),
        ]);
        \App\Models\ReportPhoto::create([
            'report_id'  => $report->id,
            'field_key'  => 'foto_lashing_tongkang',
            'action_key' => 'lashing',
            'photo_url'  => 'https://s3/lashing.jpg',
            'taken_at'   => now(),
        ]);
        \App\Models\ReportPhoto::create([
            'report_id'  => $report->id,
            'field_key'  => 'foto_barge_cast_off',
            'action_key' => 'cast_off',
            'photo_url'  => 'https://s3/castoff.jpg',
            'taken_at'   => now(),
        ]);
    }

    private function populateAndCompleteReport(Movement $movement): void
    {
        $this->populateValidReportData($movement, 1);
        $this->movementService->completeMovementReport($this->session, $this->step1, $movement, (string) $this->workerPicA->id);
    }
}

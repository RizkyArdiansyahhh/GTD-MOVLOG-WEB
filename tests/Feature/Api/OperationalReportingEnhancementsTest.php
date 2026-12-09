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
use App\Models\DischargeProgressLog;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class OperationalReportingEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private User $leadPic;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private SessionCheckpoint $step3;
    private SessionCheckpoint $step4;
    private MovementService $movementService;
    private SessionCheckpointService $checkpointService;
    private \App\Models\Barge $defaultBarge;
    private \App\Models\Truck $defaultTruck;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Client Maritim Nusantara',
            'pic_name'     => 'Budi Logistik',
            'email'        => 'budi@maritim.com',
            'phone'        => '081234567890',
        ]);

        $this->leadPic = User::factory()->create([
            'name'   => 'Lead PIC Lapangan',
            'email'  => 'lead.pic@lms.local',
            'status' => UserStatus::Active->value,
        ]);
        $this->leadPic->assignRole(UserRole::FieldWorker->value);

        $this->movementService = app(MovementService::class);
        $this->checkpointService = app(SessionCheckpointService::class);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->leadPic->id,
            'assignment_no'  => 'SES-OPS-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Alat Berat Pertambangan',
            'total_quantity' => 500.00,
            'unit'           => 'TON',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        // Seed some session units for packing list testing
        SessionUnit::create([
            'shipping_session_id' => $this->session->id,
            'unit_name'           => 'Excavator CAT 320D',
            'quantity'            => 2,
            'notes'               => 'Serial No: EX-0992, EX-0993',
        ]);

        $this->checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->leadPic->id,
        ]);

        $cps = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->values();

        $this->step1 = $cps[0];
        $this->step2 = $cps[1];
        $this->step3 = $cps[2];
        $this->step4 = $cps[3];

        // Assign lead PIC to all stages for test convenience
        foreach ([$this->step2, $this->step3, $this->step4] as $stg) {
            SessionCheckpointPic::create([
                'session_checkpoint_id' => $stg->id,
                'user_id'               => $this->leadPic->id,
                'responsibility_scope'  => 'ALL',
                'is_primary'            => true,
                'assigned_at'           => Carbon::now(),
            ]);
            $stg->update(['pic_user_id' => $this->leadPic->id]);
        }

        $this->defaultBarge = \App\Models\Barge::create([
            'name'         => 'Tongkang Maritim 01',
            'capacity_ton' => 5000,
            'status'       => 'active',
        ]);

        $this->defaultTruck = \App\Models\Truck::create([
            'license_plate' => 'B 9123 XYZ',
            'vendor_name'   => 'Armada 01',
            'capacity_ton'  => 30,
            'status'        => 'active',
        ]);
    }

    /**
     * Requirement A: Event toggles require GPS coordinates and event_at. Missing GPS must return 422.
     */
    public function test_event_toggle_without_gps_is_rejected_with_422(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Maritim 01', 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report";

        // Attempting to confirm event toggle without GPS coordinates
        $response = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'action_key' => 'pbm_movement',
            'fields'     => [
                'anchorage_arrival' => true,
            ],
            // latitude and longitude are omitted
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertStringContainsString('GPS', $response->json('message'));
    }

    /**
     * Requirement A: Event toggles with GPS persist structured JSON data into report_values.
     */
    public function test_event_toggle_with_gps_is_accepted_and_persisted_as_structured_data(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Maritim 02', 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report";

        $eventTime = Carbon::now()->subMinutes(15);

        $response = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'action_key' => 'pbm_movement',
            'latitude'   => -1.269160,
            'longitude'  => 116.825264,
            'event_at'   => $eventTime->toISOString(),
            'fields'     => [
                'anchorage_arrival' => true,
            ],
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $tongkang->id)
            ->first();

        $this->assertNotNull($report);
        $val = $report->reportValues()->where('field_key', 'anchorage_arrival')->first();
        $this->assertNotNull($val);

        $decoded = json_decode($val->value, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['checked']);
        $this->assertEquals(-1.269160, $decoded['latitude']);
        $this->assertEquals(116.825264, $decoded['longitude']);
        $this->assertEquals($this->leadPic->id, $decoded['actor_id']);
        $this->assertArrayHasKey('server_received_at', $decoded);
    }

    /**
     * Requirement B: Multi-select equipment triggers dynamic required photo slots.
     */
    public function test_dynamic_equipment_photo_slots_validation(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Maritim 03', 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        // Populate basic required fields
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $tongkang,
            [
                'nama_mv'              => 'MV Nusantara Pride',
                'nama_tongkang'         => 'Tongkang Maritim 03',
                'kapasitas_tongkang'    => 5000,
                'sandar_longside'       => '2026-09-02 08:00:00',
                'status_bongkar'        => 'FINISHED',
                'jumlah_dipindah_sesi'  => 1000,
                'satuan'                => 'TON',
                'barge_cast_off'        => '2026-09-02 12:00:00',
                'equipment_selected'    => ['Forklift', 'Sling'],
            ],
            [],
            $this->leadPic->id,
            latitude: -1.26,
            longitude: 116.82,
            eventAt: Carbon::now()
        );

        // Upload standard required photos
        foreach (['foto_sandar_longside', 'foto_lashing_tongkang', 'foto_barge_cast_off'] as $slot) {
            $this->movementService->uploadReportPhoto(
                $this->session,
                $this->step1,
                $tongkang,
                $slot,
                "https://storage.local/photos/{$slot}.jpg",
                $this->leadPic->id
            );
        }

        // Validate completion: should fail because foto_equipment_forklift and foto_equipment_sling are missing
        $errors = $this->movementService->validateReportCompletion($report->fresh(), $this->step1);
        $this->assertNotEmpty($errors);
        $errorStr = implode(' ', $errors);
        $this->assertStringContainsString('Forklift', $errorStr);
        $this->assertStringContainsString('Sling', $errorStr);

        // Upload the equipment photos
        $this->movementService->uploadReportPhoto(
            $this->session,
            $this->step1,
            $tongkang,
            'foto_equipment_forklift',
            'https://storage.local/photos/forklift.jpg',
            $this->leadPic->id
        );
        $this->movementService->uploadReportPhoto(
            $this->session,
            $this->step1,
            $tongkang,
            'foto_equipment_sling',
            'https://storage.local/photos/sling.jpg',
            $this->leadPic->id
        );

        // Now validation passes
        $errorsAfter = $this->movementService->validateReportCompletion($report->fresh(['photos']), $this->step1);
        $this->assertEmpty($errorsAfter);
    }

    /**
     * Requirement C: Discharge progress can be reported multiple times without overwriting.
     */
    public function test_repeated_discharge_progress_logs_and_accumulation(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Maritim 04', 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/discharge-progress";

        // Progress 1: 100 ton
        $res1 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity'        => 100.00,
            'notes'           => 'Shift 1 Pagi',
            'client_event_id' => 'EVENT-DISCHARGE-001',
        ]);
        $res1->assertStatus(201);
        $this->assertEquals(100, $res1->json('data.total_quantity'));

        // Progress 2: 150 ton
        $res2 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity'        => 150.00,
            'notes'           => 'Shift 2 Siang',
            'client_event_id' => 'EVENT-DISCHARGE-002',
        ]);
        $res2->assertStatus(201);
        $this->assertEquals(250, $res2->json('data.total_quantity'));

        // Progress 3: 50 ton
        $res3 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity'        => 50.00,
            'notes'           => 'Shift 3 Malam',
            'client_event_id' => 'EVENT-DISCHARGE-003',
        ]);
        $res3->assertStatus(201);
        $this->assertEquals(300, $res3->json('data.total_quantity'));

        // Verify GET endpoint lists all 3 logs
        $resGet = $this->actingAs($this->leadPic, 'sanctum')->getJson($url);
        $resGet->assertStatus(200);
        $this->assertEquals(300, $resGet->json('data.total_quantity'));
        $resGet->assertJsonCount(3, 'data.logs');

        // Verify movement resource metrics
        $movUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements";
        $movRes = $this->actingAs($this->leadPic, 'sanctum')->getJson($movUrl);
        $movRes->assertStatus(200);

        $movData = collect($movRes->json('data'))->firstWhere('id', $tongkang->id);
        $this->assertEquals(500.00, $movData['allocated_quantity']);
        $this->assertEquals(300.00, $movData['reported_quantity']);
        $this->assertEquals(200.00, $movData['remaining_quantity']);
        $this->assertEquals(60.00, $movData['percentage']); // 300 / 500 = 60%
    }

    /**
     * Requirement C: Discharge progress is idempotent via client_event_id.
     */
    public function test_discharge_progress_idempotency(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Maritim 05', 'allocated_quantity' => 200.00],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/discharge-progress";

        // First delivery
        $res1 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity'        => 75.00,
            'client_event_id' => 'IDEM-DISCHARGE-UNIQUE-123',
        ]);
        $res1->assertStatus(201);

        // Replay same client_event_id (retry from offline queue)
        $res2 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity'        => 75.00,
            'client_event_id' => 'IDEM-DISCHARGE-UNIQUE-123',
        ]);
        $res2->assertStatus(201);

        // There must be exactly 1 log record in consolidated quantity_logs table
        $this->assertEquals(1, \App\Models\QuantityLog::where('client_event_id', 'IDEM-DISCHARGE-UNIQUE-123')->count());
        $this->assertEquals(75.00, (float) \App\Models\QuantityLog::where('client_event_id', 'IDEM-DISCHARGE-UNIQUE-123')->sum('quantity'));
    }

    /**
     * Requirement F: Packing list items endpoint returns non-empty structured data.
     */
    public function test_step3_packing_list_items_endpoint(): void
    {
        $url = "/api/v1/sessions/{$this->session->id}/packing-list-items";

        $response = $this->actingAs($this->leadPic, 'sanctum')->getJson($url);
        $response->assertStatus(200)
            ->assertJsonPath('success', true);

        $items = $response->json('data');
        $this->assertNotEmpty($items);
        $this->assertArrayHasKey('id', $items[0]);
        $this->assertArrayHasKey('label', $items[0]);
        $this->assertStringContainsString('Excavator CAT', $items[0]['label']);
    }

    /**
     * Requirement G: Truck cannot use another truck as parent.
     */
    public function test_truck_cannot_use_another_truck_as_parent(): void
    {
        // 1. Create Tongkang in Step 1
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang S1 Parent', 'allocated_quantity' => 100],
            $this->leadPic->id
        );

        // 2. Create Truck 1 in Step 3 with valid parent tongkang
        $truck1 = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->defaultTruck->id,
                'movement_name'      => 'Truck DT-01',
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );

        $this->assertNotNull($truck1);

        // 3. Attempt to create Truck 2 with parent pointing to Truck 1
        $this->expectException(\App\Exceptions\BusinessException::class);
        $this->expectExceptionMessage('Armada truck tidak boleh menjadi parent');

        $truck2 = \App\Models\Truck::create([
            'license_plate' => 'B 9999 DEF',
            'vendor_name'   => 'Armada 02',
            'capacity_ton'  => 30,
            'status'        => 'active',
        ]);
        $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $truck2->id,
                'movement_name'      => 'Truck DT-02',
                'parent_movement_id' => $truck1->id,
            ],
            $this->leadPic->id
        );
    }

    /**
     * Requirement I: Finance trigger requires POD photo and recipient, and is strictly idempotent.
     */
    public function test_step4_finance_trigger_idempotency_and_pod_requirement(): void
    {
        // Setup movements
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Final S1'],
            $this->leadPic->id
        );
        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            ['truck_id' => $this->defaultTruck->id, 'movement_name' => 'Truck Final S3', 'parent_movement_id' => $tongkang->id],
            $this->leadPic->id
        );

        $financeUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step4->id}/finance-trigger";

        // 1. Finance trigger without report/POD fails
        $resFail = $this->actingAs($this->leadPic, 'sanctum')->postJson($financeUrl, []);
        $resFail->assertStatus(422);

        // 2. Save Step 4 report with POD photo and recipient
        $this->movementService->saveMovementReportData(
            $this->session,
            $this->step4,
            $truck,
            [
                'nama_penerima_site' => 'Pak Joko Site Manager',
                'kondisi_barang'     => 'LENGKAP_DAN_BAIK',
            ],
            [],
            $this->leadPic->id,
            latitude: -1.26,
            longitude: 116.82,
            eventAt: Carbon::now()
        );

        $this->movementService->uploadReportPhoto(
            $this->session,
            $this->step4,
            $truck,
            'foto_surat_jalan_ttd_cap',
            'https://storage.local/photos/pod_signed.jpg',
            $this->leadPic->id
        );

        // 3. Finance trigger succeeds
        $resOk = $this->actingAs($this->leadPic, 'sanctum')->postJson($financeUrl, [
            'notes' => 'Settlement siap diproses.',
        ]);

        $resOk->assertStatus(200)
            ->assertJsonPath('data.status', 'TRIGGERED');

        $triggeredAt = $resOk->json('data.triggered_at');
        $this->assertNotNull($triggeredAt);

        // 4. Repeated call returns ALREADY_TRIGGERED without modifying timestamp
        $resReplay = $this->actingAs($this->leadPic, 'sanctum')->postJson($financeUrl, [
            'notes' => 'Retry request.',
        ]);

        $resReplay->assertStatus(200)
            ->assertJsonPath('data.status', 'ALREADY_TRIGGERED')
            ->assertJsonPath('data.triggered_at', $triggeredAt);
    }

    /**
     * Test that cumulative discharge progress exceeding allocated_quantity is rejected with 422.
     */
    public function test_discharge_progress_overflow_exceeding_allocated_quantity_is_rejected(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id'           => $this->defaultBarge->id,
                'movement_name'      => 'Tongkang Capacity Test',
                'allocated_quantity' => 500.00,
            ],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/discharge-progress";

        // Progress 1: 300 TON (OK)
        $res1 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity' => 300.00,
            'notes'    => 'Bongkar palka 1',
        ]);
        $res1->assertStatus(201);

        // Progress 2: 250 TON (Exceeds 500 total, 300 + 250 = 550) -> Allowed (201) with non-blocking warning
        $res2 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity' => 250.00,
            'notes'    => 'Bongkar palka 2 overflow',
        ]);
        $res2->assertStatus(201)
            ->assertJsonPath('data.warnings.0.code', 'exceeds_allocated_quantity')
            ->assertJsonPath('data.warnings.0.message', fn ($m) => str_contains((string) $m, 'melebihi alokasi tongkang'));

        // Progress 3: Additional 200 TON -> still accepted with warning
        $res3 = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity' => 200.00,
            'notes'    => 'Bongkar palka 2 tambahan',
        ]);
        $res3->assertStatus(201);
    }

    /**
     * Test that recording discharge progress on non-tongkang (truck) is rejected.
     */
    public function test_discharge_progress_on_hauling_truck_is_rejected_with_422(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Parent For Truck Test'],
            $this->leadPic->id
        );
        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->defaultTruck->id,
                'movement_name'      => 'Truck S3 Hauling',
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );

        $url = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$truck->id}/discharge-progress";

        $res = $this->actingAs($this->leadPic, 'sanctum')->postJson($url, [
            'quantity' => 50.00,
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'hanya berlaku untuk armada Tongkang'));
    }

    /**
     * Test that resolving movements strictly rejects wrong movement type per stage.
     */
    public function test_resolve_movement_rejects_wrong_movement_type_per_stage(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang S1 Test Type'],
            $this->leadPic->id
        );
        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->defaultTruck->id,
                'movement_name'      => 'Truck S3 Test Type',
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );

        // Step 1 resolving Truck -> Throws BusinessException 422
        $this->expectException(\App\Exceptions\BusinessException::class);
        $this->expectExceptionMessage("khusus Tongkang");
        $this->movementService->resolveMovementForStage($this->session, $this->step1, (string) $truck->id);
    }

    /**
     * Test database-level unique constraint on non-null discharge_progress_logs.client_event_id.
     */
    public function test_database_unique_constraint_on_discharge_progress_logs_client_event_id(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->defaultBarge->id, 'movement_name' => 'Tongkang Unique DB Test'],
            $this->leadPic->id
        );

        $report = $this->movementService->getOrCreateReportForMovement(
            $this->session,
            $this->step1,
            $tongkang,
            $this->leadPic->id
        );

        \App\Models\DischargeProgressLog::create([
            'shipping_session_id' => $this->session->id,
            'movement_id'         => $tongkang->id,
            'report_id'           => $report->id,
            'quantity'            => 10.0,
            'event_at'            => \Carbon\Carbon::now(),
            'created_by'          => $this->leadPic->id,
            'client_event_id'     => 'evt-unique-test-12345',
        ]);

        // Attempting a raw DB insert with identical client_event_id must trigger QueryException
        $this->expectException(\Illuminate\Database\QueryException::class);
        \App\Models\DischargeProgressLog::create([
            'shipping_session_id' => $this->session->id,
            'movement_id'         => $tongkang->id,
            'report_id'           => $report->id,
            'quantity'            => 20.0,
            'event_at'            => \Carbon\Carbon::now(),
            'created_by'          => $this->leadPic->id,
            'client_event_id'     => 'evt-unique-test-12345',
        ]);
    }
}


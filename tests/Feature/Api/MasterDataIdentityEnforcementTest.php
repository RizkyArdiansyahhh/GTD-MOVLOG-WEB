<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Models\Barge;
use App\Models\Berth;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Movement;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\StorageLocation;
use App\Models\Truck;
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

class MasterDataIdentityEnforcementTest extends TestCase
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
    private Barge $activeBarge;
    private Barge $inactiveBarge;
    private Truck $activeTruck;
    private Truck $inactiveTruck;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Pelayaran Nusantara',
            'pic_name'     => 'Budi Logistik',
            'email'        => 'budi@pelayaran.com',
            'phone'        => '081233445566',
        ]);

        $this->leadPic = User::factory()->create([
            'name'   => 'PIC Operasional Master',
            'email'  => 'pic.master@lms.local',
            'status' => UserStatus::Active->value,
        ]);
        $this->leadPic->assignRole(UserRole::FieldWorker->value);

        $this->movementService = app(MovementService::class);
        $this->checkpointService = app(SessionCheckpointService::class);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->leadPic->id,
            'assignment_no'  => 'SES-MST-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Nickel Ore',
            'total_quantity' => 5000.00,
            'unit'           => 'TON',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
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

        $this->activeBarge = Barge::create([
            'name'         => 'BG Samudra 300',
            'capacity_ton' => 3200.00,
            'call_sign'    => 'SMD300',
            'status'       => 'active',
        ]);

        $this->inactiveBarge = Barge::create([
            'name'         => 'BG Rusak 99',
            'capacity_ton' => 2000.00,
            'status'       => 'inactive',
        ]);

        $this->activeTruck = Truck::create([
            'license_plate' => 'B 9111 GTD',
            'vendor_name'   => 'PT Armada Maju',
            'capacity_ton'  => 28.00,
            'status'        => 'active',
        ]);

        $this->inactiveTruck = Truck::create([
            'license_plate' => 'B 0000 RUS',
            'vendor_name'   => 'PT Armada Bengkel',
            'capacity_ton'  => 20.00,
            'status'        => 'inactive',
        ]);
    }

    // 1. Create Step 1 with valid active barge -> PASS
    public function test_create_step1_with_valid_active_barge_succeeds_and_inherits_capacity(): void
    {
        $movement = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id' => $this->activeBarge->id,
            ],
            $this->leadPic->id
        );

        $this->assertInstanceOf(Movement::class, $movement);
        $this->assertEquals($this->activeBarge->id, $movement->barge_id);
        $this->assertEquals($this->activeBarge->name, $movement->movement_name);
        $this->assertEquals(3200.00, (float) $movement->allocated_quantity);
        $this->assertEquals(MovementType::TRANSFER, $movement->movement_type);
        $this->assertDatabaseHas('movements', [
            'id'       => $movement->id,
            'barge_id' => $this->activeBarge->id,
        ]);
    }

    // 2. Create Step 1 with nonexistent barge -> 422
    public function test_create_step1_with_nonexistent_barge_fails_with_422(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id' => 999999, // nonexistent
            ],
            $this->leadPic->id
        );
    }

    // 3. Create Step 1 with inactive barge -> 422
    public function test_create_step1_with_inactive_barge_fails_with_422(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id' => $this->inactiveBarge->id,
            ],
            $this->leadPic->id
        );
    }

    // 4. Create Step 1 with random movement_name and no barge_id -> 422
    public function test_create_step1_with_random_name_and_no_barge_id_fails_with_422(): void
    {
        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'movement_name' => 'Tongkang Liar Tanpa Master',
            ],
            $this->leadPic->id
        );
    }

    // 5. Create Step 3 with valid active truck -> PASS
    public function test_create_step3_with_valid_active_truck_succeeds_and_inherits_capacity(): void
    {
        // Step 1 parent
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->activeTruck->id,
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );

        $this->assertInstanceOf(Movement::class, $truck);
        $this->assertEquals($this->activeTruck->id, $truck->truck_id);
        $this->assertEquals('B 9111 GTD (PT Armada Maju)', $truck->movement_name);
        $this->assertEquals(28.00, (float) $truck->allocated_quantity);
        $this->assertEquals(MovementType::HAULING, $truck->movement_type);
        $this->assertEquals($tongkang->id, $truck->parent_movement_id);
        $this->assertDatabaseHas('movements', [
            'id'       => $truck->id,
            'truck_id' => $this->activeTruck->id,
        ]);
    }

    // 6. Create Step 3 with nonexistent truck -> 422
    public function test_create_step3_with_nonexistent_truck_fails_with_422(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => 888888, // nonexistent
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );
    }

    // 7. Create Step 3 with inactive truck -> 422
    public function test_create_step3_with_inactive_truck_fails_with_422(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->inactiveTruck->id,
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );
    }

    // 8. Create Step 3 with random movement_name and no truck_id -> 422
    public function test_create_step3_with_random_name_and_no_truck_id_fails_with_422(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $this->expectException(BusinessException::class);
        $this->expectExceptionCode(422);

        $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'movement_name'      => 'Truk Liar Tanpa Master B 1234 XYZ',
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );
    }

    // 9. Verify Step 3 truck parent remains valid Step 1 Tongkang
    public function test_step3_truck_parent_must_be_step1_tongkang_in_same_session(): void
    {
        // Try creating truck with another truck as parent -> 422
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $truck1 = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->activeTruck->id,
                'parent_movement_id' => $tongkang->id,
            ],
            $this->leadPic->id
        );

        $truck2Master = Truck::create([
            'license_plate' => 'B 9222 GTD',
            'status'        => 'active',
        ]);

        $this->expectException(BusinessException::class);
        $this->expectExceptionMessage('Armada truck tidak boleh menjadi parent');

        $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $truck2Master->id,
                'parent_movement_id' => $truck1->id, // Invalid: Truck cannot be parent
            ],
            $this->leadPic->id
        );
    }

    // 10. Verify Step 2 and Step 4 lineage remains unchanged and prohibits new movement
    public function test_step2_and_step4_lineage_remains_unchanged_and_prohibits_new_movement(): void
    {
        // Attempting to register new movement on Step 2 -> Prohibited
        try {
            $this->movementService->createMovement(
                $this->session,
                $this->step2,
                ['barge_id' => $this->activeBarge->id],
                $this->leadPic->id
            );
            $this->fail('Creating new movement in Step 2 should have thrown BusinessException');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('tidak mendukung pendaftaran armada baru', $e->getMessage());
        }

        // Attempting to register new movement on Step 4 -> Prohibited
        try {
            $this->movementService->createMovement(
                $this->session,
                $this->step4,
                ['truck_id' => $this->activeTruck->id],
                $this->leadPic->id
            );
            $this->fail('Creating new movement in Step 4 should have thrown BusinessException');
        } catch (BusinessException $e) {
            $this->assertStringContainsString('tidak mendukung pendaftaran armada baru', $e->getMessage());
        }
    }

    // API Endpoint test: POST /movements via HTTP controller
    public function test_api_endpoint_enforces_barge_id_and_truck_id(): void
    {
        // Step 1 without barge_id -> 422
        $resStep1Fail = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements",
            ['movement_name' => 'Tongkang Liar']
        );
        $resStep1Fail->assertStatus(422);

        // Step 1 with valid barge_id -> 201
        $resStep1Pass = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements",
            ['barge_id' => $this->activeBarge->id]
        );
        $resStep1Pass->assertStatus(201)
            ->assertJsonPath('data.barge_id', $this->activeBarge->id)
            ->assertJsonPath('data.movement_name', $this->activeBarge->name);

        $tongkangId = $resStep1Pass->json('data.id');

        // Step 3 without truck_id -> 422
        $resStep3Fail = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements",
            [
                'movement_name'      => 'Truk Liar',
                'parent_movement_id' => $tongkangId,
            ]
        );
        $resStep3Fail->assertStatus(422);

        // Step 3 with valid truck_id -> 201
        $resStep3Pass = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements",
            [
                'truck_id'           => $this->activeTruck->id,
                'parent_movement_id' => $tongkangId,
            ]
        );
        $resStep3Pass->assertStatus(201)
            ->assertJsonPath('data.truck_id', $this->activeTruck->id)
            ->assertJsonPath('data.parent_movement_id', $tongkangId);
    }

    /**
     * Requirement: Explicit verification of capacity inheritance vs explicit override:
     * - barge capacity 500, no allocated_quantity -> 500
     * - barge capacity 500, allocated_quantity 350 -> 350
     * - truck capacity 20, no allocated_quantity -> 20
     * - truck capacity 20, allocated_quantity 15 -> 15
     */
    public function test_allocated_quantity_inheritance_and_explicit_override(): void
    {
        // 1. Barge capacity 500, no allocated_quantity -> 500
        $barge500 = Barge::create([
            'name'         => 'Tongkang 500 A',
            'capacity_ton' => 500.00,
            'status'       => 'active',
        ]);
        $mov1 = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $barge500->id],
            $this->leadPic->id
        );
        $this->assertEquals(500.00, (float) $mov1->allocated_quantity);

        // 2. Barge capacity 500, allocated_quantity 350 -> 350
        $barge500b = Barge::create([
            'name'         => 'Tongkang 500 B',
            'capacity_ton' => 500.00,
            'status'       => 'active',
        ]);
        $mov2 = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $barge500b->id, 'allocated_quantity' => 350.00],
            $this->leadPic->id
        );
        $this->assertEquals(350.00, (float) $mov2->allocated_quantity);

        // 3. Truck capacity 20, no allocated_quantity -> 20
        $truck20 = Truck::create([
            'license_plate' => 'B 2020 TON',
            'vendor_name'   => 'Vendor 20',
            'capacity_ton'  => 20.00,
            'status'        => 'active',
        ]);
        $mov3 = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            ['truck_id' => $truck20->id, 'parent_movement_id' => $mov1->id],
            $this->leadPic->id
        );
        $this->assertEquals(20.00, (float) $mov3->allocated_quantity);

        // 4. Truck capacity 20, allocated_quantity 15 -> 15
        $truck20b = Truck::create([
            'license_plate' => 'B 1515 TON',
            'vendor_name'   => 'Vendor 15',
            'capacity_ton'  => 20.00,
            'status'        => 'active',
        ]);
        $mov4 = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            ['truck_id' => $truck20b->id, 'parent_movement_id' => $mov1->id, 'allocated_quantity' => 15.00],
            $this->leadPic->id
        );
        $this->assertEquals(15.00, (float) $mov4->allocated_quantity);
    }

    /**
     * Requirement 1: Step 2 Master Identity (Berths & Storage Locations)
     * 1. valid active berth
     * 2. nonexistent berth -> 422
     * 3. inactive berth -> 422
     * 4. valid active storage
     * 5. nonexistent storage -> 422
     * 6. inactive storage -> 422
     * 7. arbitrary text rejection -> 422
     */
    public function test_step2_master_identity_enforcement_for_berths_and_storage_locations(): void
    {
        $activeBerth = Berth::create([
            'name'      => 'Dermaga 01 Pelindo Semayang',
            'port_name' => 'Pelindo Semayang',
            'status'    => 'active',
        ]);
        $inactiveBerth = Berth::create([
            'name'      => 'Dermaga Nonaktif',
            'port_name' => 'Pelindo',
            'status'    => 'inactive',
        ]);

        $activeStorage = StorageLocation::create([
            'name'      => 'Lapangan Penumpukan Staging A',
            'area_code' => 'STG-A',
            'status'    => 'active',
        ]);
        $inactiveStorage = StorageLocation::create([
            'name'      => 'Gudang Nonaktif',
            'area_code' => 'GUD-X',
            'status'    => 'inactive',
        ]);

        $movStep2 = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        // 1. Valid active berth
        $res1 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'dermaga_pelindo' => $activeBerth->id,
                ],
            ]
        );
        $res1->assertStatus(200)
            ->assertJsonPath('data.values.dermaga_pelindo', (string) $activeBerth->id)
            ->assertJsonPath('data.values.berth_id', (string) $activeBerth->id);

        // 2. Nonexistent berth -> 422
        $res2 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'dermaga_pelindo' => 99999,
                ],
            ]
        );
        $res2->assertStatus(422);

        // 3. Inactive berth -> 422
        $res3 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'dermaga_pelindo' => $inactiveBerth->id,
                ],
            ]
        );
        $res3->assertStatus(422);

        // 4. Valid active storage
        $res4 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'lokasi_storage' => $activeStorage->id,
                ],
            ]
        );
        $res4->assertStatus(200)
            ->assertJsonPath('data.values.lokasi_storage', (string) $activeStorage->id)
            ->assertJsonPath('data.values.storage_location_id', (string) $activeStorage->id);

        // 5. Nonexistent storage -> 422
        $res5 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'lokasi_storage' => 88888,
                ],
            ]
        );
        $res5->assertStatus(422);

        // 6. Inactive storage -> 422
        $res6 = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'lokasi_storage' => $inactiveStorage->id,
                ],
            ]
        );
        $res6->assertStatus(422);

        // 7. Arbitrary text rejection for both berth and storage -> 422
        $res7Berth = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'dermaga_pelindo' => 'Dermaga Semayang Liar Teks Bebas',
                ],
            ]
        );
        $res7Berth->assertStatus(422);

        $res7Storage = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$movStep2->id}/report",
            [
                'fields' => [
                    'lokasi_storage' => 'Area Parkir Liar Arbitrer',
                ],
            ]
        );
        $res7Storage->assertStatus(422);
    }

    /**
     * Requirement 2: Step 3 Driver Master Identity (Drivers)
     * - driver_id required when this field is required by the Step 3 report
     * - existing active driver accepted
     * - nonexistent driver -> 422
     * - inactive driver -> 422
     * - arbitrary driver_name alone must not satisfy master identity
     * - preserve historical records where possible
     */
    public function test_step3_driver_master_identity_enforcement(): void
    {
        $activeDriver = Driver::create([
            'name'           => 'Bambang Supriyanto',
            'phone'          => '081299887766',
            'license_number' => 'SIM-B2-9988',
            'status'         => 'active',
        ]);
        $inactiveDriver = Driver::create([
            'name'           => 'Supir Terblokir',
            'phone'          => '081200000000',
            'license_number' => 'SIM-EXPIRED',
            'status'         => 'inactive',
        ]);

        $movTongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->activeBarge->id],
            $this->leadPic->id
        );

        $movTruck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->activeTruck->id,
                'parent_movement_id' => $movTongkang->id,
            ],
            $this->leadPic->id
        );

        // 1. Existing active driver accepted via driver_id
        $resPass = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$movTruck->id}/report",
            [
                'fields' => [
                    'driver_id' => $activeDriver->id,
                ],
            ]
        );
        $resPass->assertStatus(200)
            ->assertJsonPath('data.values.driver_id', (string) $activeDriver->id)
            ->assertJsonPath('data.values.driver_name', (string) $activeDriver->id);

        // 2. Nonexistent driver -> 422
        $resNonexistent = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$movTruck->id}/report",
            [
                'fields' => [
                    'driver_id' => 77777,
                ],
            ]
        );
        $resNonexistent->assertStatus(422);

        // 3. Inactive driver -> 422
        $resInactive = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$movTruck->id}/report",
            [
                'fields' => [
                    'driver_id' => $inactiveDriver->id,
                ],
            ]
        );
        $resInactive->assertStatus(422);

        // 4. Arbitrary driver_name alone must not satisfy master identity -> 422
        $resArbitrary = $this->actingAs($this->leadPic, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$movTruck->id}/report",
            [
                'fields' => [
                    'driver_name' => 'Supir Lepas Harian',
                ],
            ]
        );
        $resArbitrary->assertStatus(422);

        // 5. Historical records preserved: reading an existing report with arbitrary historical driver name still succeeds
        $historicalReport = $this->movementService->getOrCreateReportForMovement(
            $this->session,
            $this->step3,
            $movTruck,
            (string) $this->leadPic->id
        );
        $driverField = \App\Models\TemplateField::firstOrCreate(
            ['field_key' => 'driver_name', 'template_id' => $historicalReport->report_template_id],
            ['field_name' => 'driver_name', 'label' => 'Nama Supir', 'field_type' => 'text']
        );
        ReportValue::updateOrCreate(
            [
                'report_id'         => $historicalReport->id,
                'template_field_id' => $driverField->id,
            ],
            [
                'field_key'         => 'driver_name',
                'action_key'        => 'operational',
                'value'             => 'Pak Suparman (Historis)',
            ]
        );

        $resReadHistorical = $this->actingAs($this->leadPic, 'sanctum')->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$movTruck->id}/report"
        );
        $resReadHistorical->assertStatus(200)
            ->assertJsonPath('data.values.driver_name', 'Pak Suparman (Historis)');
    }
}

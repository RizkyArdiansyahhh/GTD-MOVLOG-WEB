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
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\Truck;
use App\Models\User;
use App\Policies\PicScopePolicy;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class Stage4CleanupAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $supervisor;
    private User $staff;
    private User $allPrimaryPic;
    private User $operationalPic;
    private User $ciqpPic;
    private User $lashingPic;
    private User $nonPic;
    private Customer $customer;
    private Barge $barge1;
    private Barge $barge2;
    private Truck $truck1;
    private Truck $truck2;
    private Truck $truck3;
    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->admin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->admin->assignRole(UserRole::SuperAdmin->value);

        $this->supervisor = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->supervisor->assignRole(UserRole::Supervisor->value);

        $this->staff = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->staff->assignRole(UserRole::Staff->value);

        $this->allPrimaryPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->allPrimaryPic->assignRole(UserRole::FieldWorker->value);

        $this->operationalPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->operationalPic->assignRole(UserRole::FieldWorker->value);

        $this->ciqpPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->ciqpPic->assignRole(UserRole::FieldWorker->value);

        $this->lashingPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->lashingPic->assignRole(UserRole::FieldWorker->value);

        $this->nonPic = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->nonPic->assignRole(UserRole::FieldWorker->value);

        $this->customer = Customer::create([
            'company_name' => 'PT Stage4 Maritime',
            'email'        => 'stage4@maritime.test',
            'phone'        => '08123456789',
            'address'      => 'Balikpapan',
            'is_active'    => true,
        ]);

        $this->barge1 = Barge::create(['name' => 'BG Stage4 Alpha', 'code' => 'BG-S4-A', 'capacity' => 500, 'status' => 'active']);
        $this->barge2 = Barge::create(['name' => 'BG Stage4 Beta', 'code' => 'BG-S4-B', 'capacity' => 500, 'status' => 'active']);
        $this->truck1 = Truck::create(['license_plate' => 'KT 4001 S4', 'type' => 'Dump Truck', 'capacity' => 50, 'status' => 'active']);
        $this->truck2 = Truck::create(['license_plate' => 'KT 4002 S4', 'type' => 'Dump Truck', 'capacity' => 50, 'status' => 'active']);
        $this->truck3 = Truck::create(['license_plate' => 'KT 4003 S4', 'type' => 'Dump Truck', 'capacity' => 50, 'status' => 'active']);
        $this->driver = Driver::create(['name' => 'Pak Budi S4', 'phone' => '08199999999', 'status' => 'active']);
    }

    /**
     * @return array{0: ShippingSession, 1: array<int, SessionCheckpoint>}
     */
    private function createSessionWithCheckpoints(string $number, string $unit = 'MT'): array
    {
        $session = ShippingSession::create([
            'assignment_no'  => $number,
            'cargo_name'     => 'Kargo Stage4',
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->admin->id,
            'origin'         => 'Samarinda',
            'destination'    => 'Site Kaltim',
            'total_quantity' => 500,
            'unit'           => $unit,
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(\App\Services\SessionCheckpointService::class)->createCheckpointsForSession($session);

        $checkpoints = [];
        foreach (SessionCheckpoint::where('shipping_session_id', $session->id)->with('checkpoint')->get() as $sc) {
            $sc->update([
                'pic_user_id' => $this->allPrimaryPic->id,
                'status'      => SessionCheckpointStatus::IN_PROGRESS,
            ]);

            SessionCheckpointPic::create([
                'session_checkpoint_id' => $sc->id,
                'user_id'               => $this->allPrimaryPic->id,
                'responsibility_scope'  => 'ALL',
                'is_primary'            => true,
                'assigned_at'           => now(),
            ]);

            $checkpoints[(int) $sc->checkpoint->sequence] = $sc->fresh(['checkpoint']);
        }

        return [$session, $checkpoints];
    }

    /**
     * POINT 3: Full template action_key matrix (CHECKPOINT + MOVEMENT scopes) x 5 PIC scopes.
     */
    public function test_point3_full_template_action_keys_matrix_across_all_scopes(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-MATRIX', 'MT');
        $step1 = $cps[1];

        foreach ([
            ['user' => $this->operationalPic, 'scope' => 'OPERATIONAL'],
            ['user' => $this->ciqpPic,        'scope' => 'CIQP'],
            ['user' => $this->lashingPic,     'scope' => 'LASHING'],
        ] as $entry) {
            SessionCheckpointPic::create([
                'session_checkpoint_id' => $step1->id,
                'user_id'               => $entry['user']->id,
                'responsibility_scope'  => $entry['scope'],
                'is_primary'            => false,
                'assigned_at'           => now(),
            ]);
        }

        $actionKeys = [
            // Step 1 CHECKPOINT & MOVEMENT
            'persiapan_kapal',
            'ciqp',
            'perjalanan_pbm',
            'discharge_equipment',
            'kargo_mv',
            'sandar_longside',
            'sandar',
            'bongkar_mv',
            'lashing',
            'cast_off',
            // Step 2 CHECKPOINT & MOVEMENT
            'persiapan_port',
            'jadwal_sandar',
            'berthing',
            'discharge_port',
            'storage',
            // Step 3 CHECKPOINT & MOVEMENT
            'custom_inspection',
            'detail_kendaraan',
            'muat_barang',
            'truk_berangkat',
            'surat_jalan',
            // Step 4 MOVEMENT
            'penerimaan_site',
        ];

        $policy = app(PicScopePolicy::class);
        $actors = [
            'ALL (primary)'         => $this->allPrimaryPic,
            'OPERATIONAL (non-pri)' => $this->operationalPic,
            'CIQP'                  => $this->ciqpPic,
            'LASHING'               => $this->lashingPic,
            'non-PIC'               => $this->nonPic,
        ];

        $matrix = [];
        foreach ($actionKeys as $ak) {
            foreach ($actors as $label => $user) {
                $err = $policy->authorizeAction($user, $step1, $ak);
                $status = $err === null ? 'ALLOW' : 'DENY (403)';
                $matrix[$ak][$label] = $status;

                if ($label === 'ALL (primary)') {
                    $this->assertSame('ALLOW', $status, "ALL primary must allow {$ak}");
                } elseif ($label === 'OPERATIONAL (non-pri)') {
                    $expected = in_array($ak, ['ciqp', 'lashing'], true) ? 'DENY (403)' : 'ALLOW';
                    $this->assertSame($expected, $status, "OPERATIONAL non-primary mismatch on {$ak}");
                } elseif ($label === 'CIQP') {
                    $expected = $ak === 'ciqp' ? 'ALLOW' : 'DENY (403)';
                    $this->assertSame($expected, $status, "CIQP mismatch on {$ak}");
                } elseif ($label === 'LASHING') {
                    $expected = $ak === 'lashing' ? 'ALLOW' : 'DENY (403)';
                    $this->assertSame($expected, $status, "LASHING mismatch on {$ak}");
                } else {
                    $this->assertSame('DENY (403)', $status, "non-PIC must deny {$ak}");
                }
            }
        }

        // Also spot-check HTTP endpoint enforcement for CHECKPOINT-scoped operational action (persiapan_kapal)
        $resOpCheckpoint = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/general-report", [
                'action_key' => 'persiapan_kapal',
                'fields'     => ['kesiapan_unit' => 'Siap'],
            ]);
        $this->assertContains($resOpCheckpoint->status(), [200, 201]);

        $resCiqpOnPersiapan = $this->actingAs($this->ciqpPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/general-report", [
                'action_key' => 'persiapan_kapal',
                'fields'     => ['kesiapan_unit' => 'Denied'],
            ]);
        $resCiqpOnPersiapan->assertStatus(403);

        file_put_contents('/tmp/stage4_full_matrix.json', json_encode($matrix, JSON_PRETTY_PRINT));
    }

    /**
     * POINT 3: Cancel movement allowed without report/logs (200), rejected with report or quantity_log (422).
     */
    public function test_point3_cancel_movement_without_report_vs_with_report_or_quantity_log(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-CANCEL', 'MT');
        $step1 = $cps[1];
        $item = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 200,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        // 1. Movement without reports or logs -> cancel succeeds (200)
        $movClean = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name'      => 'BG Clean Cancel',
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
            ])->assertCreated()->json('data.id');

        // 0. Cancel without reason, whitespace reason, or >255 chars -> rejected 422
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movClean}/cancel")
            ->assertStatus(422);
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movClean}/cancel", ['reason' => '   '])
            ->assertStatus(422);
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movClean}/cancel", ['reason' => str_repeat('a', 256)])
            ->assertStatus(422);

        // 1b. Cancel with valid reason -> 200 OK, stores cancelled_by + cancel_reason + activity log
        $resCancelClean = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movClean}/cancel", [
                'reason' => 'Salah input nama tongkang',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancelled_by', (string) $this->allPrimaryPic->id)
            ->assertJsonPath('data.cancel_reason', 'Salah input nama tongkang');
        $this->assertNotNull($resCancelClean->json('data.cancelled_at'));

        $cancelActivity = \Spatie\Activitylog\Models\Activity::where('subject_type', Movement::class)
            ->where('subject_id', $movClean)
            ->where('description', 'cancel_movement')
            ->first();
        $this->assertNotNull($cancelActivity);
        $this->assertSame((string) $this->allPrimaryPic->id, (string) $cancelActivity->causer_id);
        $this->assertSame('Salah input nama tongkang', $cancelActivity->properties->get('reason'));

        // 2. Movement WITH report data -> cancel rejected (422)
        $movWithReport = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name'      => 'BG With Report',
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
            ])->assertCreated()->json('data.id');

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$movWithReport}/report", [
                'description' => 'Tongkang sudah sandar',
            ])->assertOk();

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movWithReport}/cancel", [
                'reason' => 'Attempt cancel with report',
            ])
            ->assertStatus(422);

        // 3. Movement WITH quantity_log -> cancel rejected (422)
        $movWithLog = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name'      => 'BG With QuantityLog',
                'barge_id'           => $this->barge2->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
            ])->assertCreated()->json('data.id');

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$movWithLog}/discharge-progress", [
                'quantity'             => 20,
                'packing_list_item_id' => $item->id,
            ])->assertCreated();

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/movements/{$movWithLog}/cancel", [
                'reason' => 'Attempt cancel with log',
            ])
            ->assertStatus(422);
    }

    /**
     * POINT 4a: cargo_type = MIXED when session has COUNT + BULK; weighbridge photo follows selected item's measure_type only.
     */
    public function test_point4a_mixed_cargo_type_and_weighbridge_photo_follows_item_measure_type(): void
    {
        Storage::fake('public');
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-MIXED', 'UNIT');
        $step1 = $cps[1];
        $step3 = $cps[3];

        $countItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator PC200',
            'total_quantity'      => 2,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);

        $bulkItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 2,
            'item_name'           => 'Batu Bara Thermal',
            'total_quantity'      => 100,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $derived = app(PackingListProgressService::class)->refreshSessionCargoType($session);
        $this->assertSame('MIXED', $derived);
        $this->assertSame('MIXED', $session->fresh()->cargo_type);

        // Register parent Tongkang
        $tongkangId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name'      => 'BG Mixed 01',
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
            ])->assertCreated()->json('data.id');

        // Truck A loads COUNT item -> NO foto_tiket_timbang required
        $truckCountId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'movement_name'      => 'Truk Count A',
                'parent_movement_id' => $tongkangId,
                'truck_id'           => $this->truck1->id,
                'driver_id'          => $this->driver->id,
                'allocated_quantity' => 2,
                'allocated_unit'     => 'UNIT',
            ])->assertCreated()->json('data.id');

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckCountId}/report", [
                'latitude'   => -1.2379,
                'longitude'  => 116.8529,
                'fields'     => [
                    'license_plate'     => 'KT 4001 S4',
                    'driver_id'         => $this->driver->id,
                    'driver_name'       => $this->driver->name,
                    'packing_list_item' => $countItem->id,
                    'quantity_moved'    => 2,
                    'satuan'            => 'UNIT',
                    'truk_berangkat'    => now()->toISOString(),
                ],
            ])->assertOk();

        // Upload required Step 3 photos EXCEPT foto_tiket_timbang
        foreach (['foto_truk_depan', 'foto_truk_samping', 'foto_sim_supir', 'foto_stnk_truk', 'foto_lashing_truk', 'foto_truk_berangkat', 'foto_surat_jalan'] as $slot) {
            $this->actingAs($this->allPrimaryPic, 'sanctum')
                ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckCountId}/report/photos", [
                    'photo'      => UploadedFile::fake()->image("{$slot}.jpg"),
                    'field_key'  => $slot,
                ])->assertCreated();
        }

        // Complete Truck A (COUNT item in MIXED session) -> MUST SUCCEED without foto_tiket_timbang
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckCountId}/report/complete")
            ->assertOk();

        // Truck B loads BULK item -> MUST REQUIRE foto_tiket_timbang
        $truckBulkId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'movement_name'      => 'Truk Bulk B',
                'parent_movement_id' => $tongkangId,
                'truck_id'           => $this->truck2->id,
                'driver_id'          => $this->driver->id,
                'allocated_quantity' => 50,
                'allocated_unit'     => 'MT',
            ])->assertCreated()->json('data.id');

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report", [
                'latitude'   => -1.2379,
                'longitude'  => 116.8529,
                'fields'     => [
                    'license_plate'     => 'KT 4002 S4',
                    'driver_id'         => $this->driver->id,
                    'driver_name'       => $this->driver->name,
                    'packing_list_item' => $bulkItem->id,
                    'quantity_moved'    => 35.5,
                    'satuan'            => 'MT',
                    'truk_berangkat'    => now()->toISOString(),
                ],
            ])->assertOk();

        foreach (['foto_truk_depan', 'foto_truk_samping', 'foto_sim_supir', 'foto_stnk_truk', 'foto_lashing_truk', 'foto_truk_berangkat', 'foto_surat_jalan'] as $slot) {
            $this->actingAs($this->allPrimaryPic, 'sanctum')
                ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/photos", [
                    'photo'      => UploadedFile::fake()->image("{$slot}.jpg"),
                    'field_key'  => $slot,
                ])->assertCreated();
        }

        // Without foto_tiket_timbang -> 422
        $failRes = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/complete");
        $failRes->assertStatus(422);
        $this->assertStringContainsString('Foto Tiket Timbang', json_encode($failRes->json()));

        // Upload foto_tiket_timbang -> completes 200
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/photos", [
                'photo'      => UploadedFile::fake()->image('tiket_timbang.jpg'),
                'field_key'  => 'foto_tiket_timbang',
                'action_key' => 'muat_barang',
            ])->assertCreated();

        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/complete")
            ->assertOk();
    }

    /**
     * POINT 4b & POINT 5: unit_mismatch non-blocking warning on truck & tongkang + packing-list-progress, NO conversion.
     */
    public function test_point4b_and_point5_unit_mismatch_non_blocking_warning_without_conversion(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-MISMATCH', 'MT');
        $step1 = $cps[1];
        $step3 = $cps[3];

        $bulkItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 100,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $countItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 2,
            'item_name'           => 'Excavator',
            'total_quantity'      => 4,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);

        // Tongkang allocated in TON (alias of MT)
        $tongkangId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name'      => 'BG Alias TON',
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'TON',
            ])->assertCreated()->json('data.id');

        // 1. Logging MT on TON tongkang -> alias matches -> NO unit_mismatch
        $resMatch = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkangId}/discharge-progress", [
                'quantity'             => 40,
                'packing_list_item_id' => $bulkItem->id,
            ])->assertCreated();
        $matchCodes = collect($resMatch->json('data.warnings'))->pluck('code')->all();
        $this->assertNotContains('unit_mismatch', $matchCodes);

        // 2. Logging UNIT on TON tongkang -> non-blocking unit_mismatch warning, NO conversion
        $resMismatchTongkang = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$tongkangId}/discharge-progress", [
                'quantity'             => 2,
                'packing_list_item_id' => $countItem->id,
            ])->assertCreated();
        $tkCodes = collect($resMismatchTongkang->json('data.warnings'))->pluck('code')->all();
        $this->assertContains('unit_mismatch', $tkCodes);

        // 3. Step 3 Truck allocated in UNIT loads MT item -> non-blocking unit_mismatch warning, NO conversion
        $truckId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'movement_name'      => 'Truk Unit Mismatch',
                'parent_movement_id' => $tongkangId,
                'truck_id'           => $this->truck1->id,
                'driver_id'          => $this->driver->id,
                'allocated_quantity' => 10,
                'allocated_unit'     => 'UNIT',
            ])->assertCreated()->json('data.id');

        $resTruckReport = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckId}/report", [
                'action_key' => 'muat_barang',
                'fields'     => [
                    'packing_list_item_id' => $bulkItem->id,
                    'quantity_moved'       => 25.5,
                ],
            ])->assertOk();
        $truckWarnCodes = collect($resTruckReport->json('warnings'))->pluck('code')->all();
        $this->assertContains('unit_mismatch', $truckWarnCodes);

        // Verify NO conversion occurred in quantity_logs
        $truckLog = QuantityLog::where('movement_id', $truckId)->whereNull('voided_at')->firstOrFail();
        $this->assertEquals(25.5, (float) $truckLog->quantity);
        $this->assertSame('MT', $truckLog->unit);

        // 4. Endpoint packing-list-progress on Step 1 & Step 3 includes unit_mismatch warning & has_unit_mismatch=true
        $prog1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()->json('data');
        $this->assertContains('unit_mismatch', collect($prog1['warnings'])->pluck('code')->all());
        $this->assertTrue($prog1['movements'][0]['has_unit_mismatch']);
        $this->assertEquals(40.0, $prog1['movements'][0]['reported_quantity']); // UNIT log NOT converted/added

        $prog3 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/packing-list-progress")
            ->assertOk()->json('data');
        $this->assertContains('unit_mismatch', collect($prog3['warnings'])->pluck('code')->all());
        $this->assertTrue($prog3['movements'][0]['has_unit_mismatch']);
    }

    /**
     * POINT 4c (i): Realistic Coal-only (MT) E2E: 2 tongkang + 3 truk.
     */
    public function test_point4c_realistic_e2e_coal_only_2_tongkang_3_truk(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-COAL', 'MT');
        $coal = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara Thermal 5000 kcal',
            'total_quantity'      => 500,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);
        app(PackingListProgressService::class)->refreshSessionCargoType($session);
        $this->assertSame('BULK', $session->fresh()->cargo_type);

        // 2 Tongkang: Alpha 300 MT, Beta 200 MT
        $bgA = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements", [
                'movement_name' => 'BG Coal Alpha', 'barge_id' => $this->barge1->id, 'allocated_quantity' => 300, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');
        $bgB = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements", [
                'movement_name' => 'BG Coal Beta', 'barge_id' => $this->barge2->id, 'allocated_quantity' => 200, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');

        // Step 1 bongkar_mv
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements/{$bgA}/discharge-progress", [
                'quantity' => 300.0, 'packing_list_item_id' => $coal->id,
            ])->assertCreated();
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements/{$bgB}/discharge-progress", [
                'quantity' => 199.0, 'packing_list_item_id' => $coal->id,
            ])->assertCreated();

        // 3 Truk: DT-01 & DT-02 under Alpha, DT-03 under Beta
        $dt1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements", [
                'movement_name' => 'DT Coal 01', 'parent_movement_id' => $bgA, 'truck_id' => $this->truck1->id, 'driver_id' => $this->driver->id, 'allocated_quantity' => 150, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');
        $dt2 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements", [
                'movement_name' => 'DT Coal 02', 'parent_movement_id' => $bgA, 'truck_id' => $this->truck2->id, 'driver_id' => $this->driver->id, 'allocated_quantity' => 150, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');
        $dt3 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements", [
                'movement_name' => 'DT Coal 03', 'parent_movement_id' => $bgB, 'truck_id' => $this->truck3->id, 'driver_id' => $this->driver->id, 'allocated_quantity' => 200, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');

        // Step 3 muat_barang
        foreach ([[$dt1, 150.0], [$dt2, 149.2], [$dt3, 199.0]] as [$tid, $qty]) {
            $this->actingAs($this->allPrimaryPic, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements/{$tid}/report", [
                    'action_key' => 'muat_barang',
                    'fields'     => ['packing_list_item_id' => $coal->id, 'quantity_moved' => $qty],
                ])->assertOk();
        }

        $p1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/packing-list-progress")
            ->assertOk()->json('data');
        $p3 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/packing-list-progress")
            ->assertOk()->json('data');

        $this->assertCount(2, $p1['movements']);
        $this->assertCount(3, $p3['movements']);
        $this->assertEquals(100.0, $p1['movements'][0]['progress_percent']);
        $this->assertEquals(99.5, $p1['movements'][1]['progress_percent']);
        $this->assertEquals(99.73, $p3['movements'][0]['parent_progress_percent']); // 299.2 / 300
        $this->assertEquals(99.5, $p3['movements'][2]['parent_progress_percent']);  // 199 / 200

        file_put_contents('/tmp/stage4_e2e_coal.json', json_encode([
            'step_1_movements' => $p1['movements'],
            'step_3_movements' => $p3['movements'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * POINT 4c (ii): Realistic Heavy Equipment-only (UNIT) E2E: 2 tongkang + 2 truk.
     */
    public function test_point4c_realistic_e2e_heavy_equipment_only_2_tongkang_2_truk(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-EQUIP', 'UNIT');
        $exc = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator PC200',
            'total_quantity'      => 4,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);
        $dozer = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 2,
            'item_name'           => 'Bulldozer D85',
            'total_quantity'      => 2,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);
        app(PackingListProgressService::class)->refreshSessionCargoType($session);
        $this->assertSame('COUNT', $session->fresh()->cargo_type);

        // 2 Tongkang: Alat-01 (4 UNIT), Alat-02 (2 UNIT)
        $bg1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements", [
                'movement_name' => 'BG Alat 01', 'barge_id' => $this->barge1->id, 'allocated_quantity' => 4, 'allocated_unit' => 'UNIT',
            ])->assertCreated()->json('data.id');
        $bg2 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements", [
                'movement_name' => 'BG Alat 02', 'barge_id' => $this->barge2->id, 'allocated_quantity' => 2, 'allocated_unit' => 'UNIT',
            ])->assertCreated()->json('data.id');

        // Step 1 bongkar_mv
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements/{$bg1}/discharge-progress", [
                'quantity' => 4, 'packing_list_item_id' => $exc->id,
            ])->assertCreated();
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/movements/{$bg2}/discharge-progress", [
                'quantity' => 2, 'packing_list_item_id' => $dozer->id,
            ])->assertCreated();

        // 2 Truk: Lowboy-01 under BG Alat 01, Lowboy-02 under BG Alat 02
        $lb1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements", [
                'movement_name' => 'LB Alat 01', 'parent_movement_id' => $bg1, 'truck_id' => $this->truck1->id, 'driver_id' => $this->driver->id, 'allocated_quantity' => 4, 'allocated_unit' => 'UNIT',
            ])->assertCreated()->json('data.id');
        $lb2 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements", [
                'movement_name' => 'LB Alat 02', 'parent_movement_id' => $bg2, 'truck_id' => $this->truck2->id, 'driver_id' => $this->driver->id, 'allocated_quantity' => 2, 'allocated_unit' => 'UNIT',
            ])->assertCreated()->json('data.id');

        // Step 3 muat_barang
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements/{$lb1}/report", [
                'action_key' => 'muat_barang',
                'fields'     => ['packing_list_item_id' => $exc->id, 'quantity_moved' => 4],
            ])->assertOk();
        $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/movements/{$lb2}/report", [
                'action_key' => 'muat_barang',
                'fields'     => ['packing_list_item_id' => $dozer->id, 'quantity_moved' => 2],
            ])->assertOk();

        $p1 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[1]->id}/packing-list-progress")
            ->assertOk()->json('data');
        $p3 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$cps[3]->id}/packing-list-progress")
            ->assertOk()->json('data');

        $this->assertCount(2, $p1['movements']);
        $this->assertCount(2, $p3['movements']);
        $this->assertEquals(100.0, $p1['movements'][0]['progress_percent']);
        $this->assertEquals(100.0, $p1['movements'][1]['progress_percent']);
        $this->assertEquals(100.0, $p3['movements'][0]['parent_progress_percent']);
        $this->assertEquals(100.0, $p3['movements'][1]['parent_progress_percent']);

        file_put_contents('/tmp/stage4_e2e_equipment.json', json_encode([
            'step_1_movements' => $p1['movements'],
            'step_3_movements' => $p3['movements'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * POINT 4d: Void discharge-progress authorization, optional reason, and double-void idempotency.
     */
    public function test_point4d_void_discharge_progress_auth_optional_reason_and_double_void(): void
    {
        [$session, $cps] = $this->createSessionWithCheckpoints('SES-S4-VOID', 'MT');
        $step1 = $cps[1];

        foreach ([
            ['user' => $this->operationalPic, 'scope' => 'OPERATIONAL'],
            ['user' => $this->ciqpPic,        'scope' => 'CIQP'],
            ['user' => $this->lashingPic,     'scope' => 'LASHING'],
        ] as $entry) {
            SessionCheckpointPic::create([
                'session_checkpoint_id' => $step1->id,
                'user_id'               => $entry['user']->id,
                'responsibility_scope'  => $entry['scope'],
                'is_primary'            => false,
                'assigned_at'           => now(),
            ]);
        }

        $item = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 100,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $bgId = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'movement_name' => 'BG Void Test', 'barge_id' => $this->barge1->id, 'allocated_quantity' => 100, 'allocated_unit' => 'MT',
            ])->assertCreated()->json('data.id');

        $log1Id = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bgId}/discharge-progress", [
                'quantity' => 30, 'packing_list_item_id' => $item->id,
            ])->assertCreated()->json('data.log.id');

        $log2Id = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bgId}/discharge-progress", [
                'quantity' => 20, 'packing_list_item_id' => $item->id,
            ])->assertCreated()->json('data.log.id');

        $voidUrl1 = "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bgId}/discharge-progress/{$log1Id}/void";
        $voidUrl2 = "/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bgId}/discharge-progress/{$log2Id}/void";

        // Denied roles/scopes -> 403
        foreach ([$this->ciqpPic, $this->lashingPic, $this->nonPic, $this->supervisor, $this->staff] as $deniedUser) {
            $this->actingAs($deniedUser, 'sanctum')->postJson($voidUrl1, ['reason' => 'Unauthorized'])->assertStatus(403);
        }

        // Missing, whitespace, or >255 chars reason -> rejected 422
        $this->actingAs($this->operationalPic, 'sanctum')->postJson($voidUrl1)->assertStatus(422);
        $this->actingAs($this->operationalPic, 'sanctum')->postJson($voidUrl1, ['reason' => '   '])->assertStatus(422);
        $this->actingAs($this->operationalPic, 'sanctum')->postJson($voidUrl1, ['reason' => str_repeat('x', 256)])->assertStatus(422);

        // Allowed: OPERATIONAL non-primary PIC WITH valid reason -> 200 OK, stores voided_by & activity log
        $resVoid1 = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson($voidUrl1, ['reason' => 'Salah catat shift malam'])
            ->assertOk();
        $this->assertSame('Salah catat shift malam', $resVoid1->json('data.log.void_reason'));
        $this->assertSame((string) $this->operationalPic->id, $resVoid1->json('data.log.voided_by'));
        $this->assertEquals(20.0, (float) $resVoid1->json('data.total_quantity'));
        $firstVoidedAt = $resVoid1->json('data.log.voided_at');

        $voidActivity = \Spatie\Activitylog\Models\Activity::where('subject_type', QuantityLog::class)
            ->where('subject_id', $log1Id)
            ->where('description', 'void_discharge_progress')
            ->first();
        $this->assertNotNull($voidActivity);
        $this->assertSame((string) $this->operationalPic->id, (string) $voidActivity->causer_id);
        $this->assertSame('Salah catat shift malam', $voidActivity->properties->get('void_reason'));

        // Double-void on log1 -> idempotent 200, keeps original voided_at, voided_by, and void_reason
        $resDoubleVoid = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson($voidUrl1, ['reason' => 'Second attempt'])
            ->assertOk();
        $this->assertSame($firstVoidedAt, $resDoubleVoid->json('data.log.voided_at'));
        $this->assertSame((string) $this->operationalPic->id, $resDoubleVoid->json('data.log.voided_by'));
        $this->assertSame('Salah catat shift malam', $resDoubleVoid->json('data.log.void_reason'));
        $this->assertEquals(20.0, (float) $resDoubleVoid->json('data.total_quantity'));

        // Allowed: ALL primary PIC WITH custom reason
        $resVoid2 = $this->actingAs($this->allPrimaryPic, 'sanctum')
            ->postJson($voidUrl2, ['reason' => 'Salah ketik timbangan'])
            ->assertOk();
        $this->assertSame('Salah ketik timbangan', $resVoid2->json('data.log.void_reason'));
        $this->assertSame((string) $this->allPrimaryPic->id, $resVoid2->json('data.log.voided_by'));
        $this->assertEquals(0.0, (float) $resVoid2->json('data.total_quantity'));
    }
}

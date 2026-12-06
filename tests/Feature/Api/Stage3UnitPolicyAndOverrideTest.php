<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\Truck;
use App\Models\User;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use App\Services\SessionCheckpointService;
use Database\Seeders\ReportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class Stage3UnitPolicyAndOverrideTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $supervisor;
    private User $staff;
    private User $picAll;
    private User $picOperational;
    private User $picCiqp;
    private User $picLashing;
    private User $nonPicWorker;
    private Customer $customer;
    private Barge $barge1;
    private Barge $barge2;
    private Truck $truck1;

    protected function setUp(): void
    {
        parent::setUp();

        $activeDb = DB::connection()->getDatabaseName();
        $this->assertSame('lms_db_testing', $activeDb);

        foreach (['super-admin', 'supervisor', 'staff', 'field-worker'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super-admin');

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');

        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');

        $this->picAll = User::factory()->create();
        $this->picAll->assignRole('field-worker');

        $this->picOperational = User::factory()->create();
        $this->picOperational->assignRole('field-worker');

        $this->picCiqp = User::factory()->create();
        $this->picCiqp->assignRole('field-worker');

        $this->picLashing = User::factory()->create();
        $this->picLashing->assignRole('field-worker');

        $this->nonPicWorker = User::factory()->create();
        $this->nonPicWorker->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Stage 3 Test',
            'email'        => 'stage3@test.local',
        ]);

        foreach ([
            1 => 'Kapal',
            2 => 'Tongkang',
            3 => 'Pelabuhan',
            4 => 'Site',
        ] as $seq => $name) {
            Checkpoint::firstOrCreate(
                ['sequence' => $seq],
                ['name' => $name, 'description' => "Tahap {$seq}"]
            );
        }

        $this->seed(ReportTemplateSeeder::class);

        $this->barge1 = Barge::create(['name' => 'BG Unit Test 01', 'capacity_ton' => 100, 'status' => 'active']);
        $this->barge2 = Barge::create(['name' => 'BG Unit Test 02', 'capacity_ton' => 100, 'status' => 'active']);
        $this->truck1 = Truck::create(['license_plate' => 'KT 3001 ST3', 'capacity_ton' => 30, 'status' => 'active']);
    }

    private function createSession(string $assignmentNo): array
    {
        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();
        $session = ShippingSession::create([
            'customer_id'           => $this->customer->id,
            'created_by'            => $this->superAdmin->id,
            'assignment_no'         => $assignmentNo,
            'cargo_name'            => 'Stage 3 Cargo',
            'total_quantity'        => 100,
            'unit'                  => 'MT',
            'status'                => ShippingSessionStatus::IN_TRANSIT,
            'current_checkpoint_id' => $cp1->id,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session);
        $steps = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy(fn ($sc) => $sc->checkpoint->sequence)
            ->values();

        foreach ($steps as $sc) {
            $sc->update([
                'pic_user_id' => $this->picAll->id,
                'status'      => SessionCheckpointStatus::IN_PROGRESS,
            ]);
            app(SessionCheckpointService::class)->assignCheckpoint($sc, (string) $this->picAll->id, 'ALL', true);
        }

        return [$session, $steps[0], $steps[1], $steps[2], $steps[3]];
    }

    public function test_point1_single_unit_aliases_ton_mt_metric_ton_and_over_allocation_warning(): void
    {
        [$session, $step1, , $step3] = $this->createSession('ST3-SINGLE-ALIAS-01');

        $coal = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 200.0,
            'unit'                => 'METRIC TON',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        // Barge allocated in "TON" (alias of MT = METRIC TON)
        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            [
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100.0,
                'allocated_unit'     => 'ton',
            ],
            $this->picAll->id
        );

        // Log 120 METRIC TON on barge -> 120% with exceeds_allocated_quantity warning
        $this->actingAs($this->picAll, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress", [
                'quantity'             => 120.0,
                'packing_list_item_id' => $coal->id,
            ])
            ->assertCreated();

        $p1 = $this->actingAs($this->picAll, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        $this->assertEquals(120.0, $p1['movements'][0]['reported_quantity']);
        $this->assertEquals(120.0, $p1['movements'][0]['progress_percent']);
        $this->assertTrue($p1['movements'][0]['exceeds_allocated_quantity']);
        $this->assertContains('exceeds_allocated_quantity', collect($p1['warnings'])->pluck('code')->all());

        // Step 3 Truck reports 110 METRIC TON against parent Tongkang allocated 100 ton -> 110% + warning
        $truck = app(MovementService::class)->createMovement(
            $session,
            $step3,
            [
                'truck_id'           => $this->truck1->id,
                'parent_movement_id' => $barge->id,
            ],
            $this->picAll->id
        );

        $this->actingAs($this->picAll, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truck->id}/report", [
                'action_key' => 'muat_barang',
                'fields'     => [
                    'packing_list_item_id' => $coal->id,
                    'quantity_moved'       => 110.0,
                ],
            ])
            ->assertOk();

        $p3 = $this->actingAs($this->picAll, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        $this->assertEquals(110.0, $p3['movements'][0]['parent_trucks_reported_quantity']);
        $this->assertEquals(110.0, $p3['movements'][0]['parent_progress_percent']);
        $this->assertTrue($p3['movements'][0]['exceeds_allocated_quantity']);
        $this->assertContains('exceeds_allocated_quantity', collect($p3['warnings'])->pluck('code')->all());
    }

    public function test_point1_mixed_units_and_null_allocated_unit_per_movement_rules(): void
    {
        [$session, $step1, , $step3] = $this->createSession('ST3-MIXED-UNIT-01');

        $unitItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator',
            'total_quantity'      => 4,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);
        $mtItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 2,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 100.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        // Barge 1: allocated 100 MT; receives 4 UNIT + 100 MT -> 100% (NOT 104%)
        $bargeMt = app(MovementService::class)->createMovement(
            $session,
            $step1,
            [
                'barge_id'           => $this->barge1->id,
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
            ],
            $this->picAll->id
        );
        // Barge 2: allocated_unit = NULL -> NO percentage, shows reported_by_unit breakdown
        $bargeNullUnit = app(MovementService::class)->createMovement(
            $session,
            $step1,
            [
                'barge_id'           => $this->barge2->id,
                'allocated_quantity' => 50,
            ],
            $this->picAll->id
        );
        $bargeNullUnit->update(['allocated_unit' => null]);

        foreach ([$bargeMt, $bargeNullUnit] as $b) {
            CiqpRecord::updateOrCreate(['movement_id' => $b->id], [
                'shipping_session_id' => $session->id,
                'ciqp_number'         => 'CIQP-' . $b->id,
                'status'              => 'CLEARED',
                'approval_photo_url'  => 'https://example.test/ciqp.jpg',
            ]);
        }

        // Report 4 UNIT + 100 MT on Barge 1
        $this->actingAs($this->picAll, 'sanctum')->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeMt->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['packing_list_item_id' => $unitItem->id, 'jumlah_dipindah_sesi' => 4],
        ])->assertOk();
        $this->actingAs($this->picAll, 'sanctum')->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeMt->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['packing_list_item_id' => $mtItem->id, 'jumlah_dipindah_sesi' => 100],
        ])->assertOk();

        // Report 2 UNIT + 25 MT on Barge 2 (allocated_unit NULL)
        $this->actingAs($this->picAll, 'sanctum')->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeNullUnit->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['packing_list_item_id' => $unitItem->id, 'jumlah_dipindah_sesi' => 2],
        ])->assertOk();
        $this->actingAs($this->picAll, 'sanctum')->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeNullUnit->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['packing_list_item_id' => $mtItem->id, 'jumlah_dipindah_sesi' => 25],
        ])->assertOk();

        $p1 = $this->actingAs($this->picAll, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        $m1 = collect($p1['movements'])->firstWhere('id', $bargeMt->id);
        $m2 = collect($p1['movements'])->firstWhere('id', $bargeNullUnit->id);

        $this->assertEquals(100.0, $m1['reported_quantity']);
        $this->assertEquals(100.0, $m1['progress_percent']);
        $this->assertFalse($m1['exceeds_allocated_quantity']);
        $this->assertCount(2, $m1['reported_by_unit']);

        $this->assertNull($m2['allocated_unit']);
        $this->assertNull($m2['progress_percent']);
        $this->assertNull($m2['reported_quantity']);
        $this->assertCount(2, $m2['reported_by_unit']);

        // Truck under Barge 1 (100 MT) reports ONLY 4 UNIT (different unit) -> parent progress = 0%, NOT 4%
        $truck = app(MovementService::class)->createMovement(
            $session,
            $step3,
            ['truck_id' => $this->truck1->id, 'parent_movement_id' => $bargeMt->id],
            $this->picAll->id
        );
        $this->actingAs($this->picAll, 'sanctum')->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truck->id}/report", [
            'action_key' => 'muat_barang',
            'fields'     => ['packing_list_item_id' => $unitItem->id, 'quantity_moved' => 4],
        ])->assertOk();

        $p3 = $this->actingAs($this->picAll, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        $this->assertEquals(0.0, $p3['movements'][0]['parent_trucks_reported_quantity']);
        $this->assertEquals(0.0, $p3['movements'][0]['parent_progress_percent']);
        $this->assertEquals(4.0, $p3['movements'][0]['reported_by_unit'][0]['quantity']);
        $this->assertSame('UNIT', $p3['movements'][0]['reported_by_unit'][0]['unit']);
    }

    public function test_point2_centralized_pic_scope_policy_matrix_across_all_endpoints(): void
    {
        Storage::fake('public');
        [$session, $step1] = $this->createSession('ST3-SCOPE-MATRIX-01');

        $svc = app(SessionCheckpointService::class);
        $svc->assignCheckpoint($step1, (string) $this->picOperational->id, 'OPERATIONAL', false);
        $svc->assignCheckpoint($step1, (string) $this->picCiqp->id, 'CIQP', false);
        $svc->assignCheckpoint($step1, (string) $this->picLashing->id, 'LASHING', false);

        // Shared barge with CLEARED CIQP for report/photo/discharge/update probes
        $sharedBarge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            ['barge_id' => $this->barge1->id, 'allocated_quantity' => 500, 'allocated_unit' => 'MT'],
            $this->picAll->id
        );
        CiqpRecord::updateOrCreate(['movement_id' => $sharedBarge->id], [
            'shipping_session_id' => $session->id,
            'ciqp_number'         => 'CIQP-MAT-01',
            'status'              => 'CLEARED',
            'approval_photo_url'  => 'https://example.test/ciqp.jpg',
        ]);

        // Unstarted barge for cancel probe
        $cancelTargetIdx = 0;
        $makeCancelTarget = function () use ($session, $step1, &$cancelTargetIdx): Movement {
            $cancelTargetIdx++;
            $b = Barge::create(['name' => "BG Cancel Matrix {$cancelTargetIdx}", 'capacity_ton' => 100, 'status' => 'active']);
            return app(MovementService::class)->createMovement(
                $session,
                $step1,
                ['barge_id' => $b->id],
                $this->picAll->id
            );
        };

        $actors = [
            'ALL (primary)'         => $this->picAll,
            'OPERATIONAL (non-pri)' => $this->picOperational,
            'CIQP'                  => $this->picCiqp,
            'LASHING'               => $this->picLashing,
            'non-PIC'               => $this->nonPicWorker,
        ];

        $expected = [
            'ALL (primary)'         => ['mov.store' => 201, 'mov.update' => 200, 'mov.cancel' => 200, 'rpt.bongkar_mv' => 200, 'rpt.ciqp' => [200, 201], 'photo.lashing' => 201, 'dpl.store' => 201, 'dpl.void' => 200, 'photo.bongkar_mv' => 201, 'photo.ciqp' => 201],
            'OPERATIONAL (non-pri)' => ['mov.store' => 201, 'mov.update' => 200, 'mov.cancel' => 200, 'rpt.bongkar_mv' => 200, 'rpt.ciqp' => 403, 'photo.lashing' => 403, 'dpl.store' => 201, 'dpl.void' => 200, 'photo.bongkar_mv' => 201, 'photo.ciqp' => 403],
            'CIQP'                  => ['mov.store' => 403, 'mov.update' => 403, 'mov.cancel' => 403, 'rpt.bongkar_mv' => 403, 'rpt.ciqp' => [200, 201], 'photo.lashing' => 403, 'dpl.store' => 403, 'dpl.void' => 403, 'photo.bongkar_mv' => 403, 'photo.ciqp' => 201],
            'LASHING'               => ['mov.store' => 403, 'mov.update' => 403, 'mov.cancel' => 403, 'rpt.bongkar_mv' => 403, 'rpt.ciqp' => 403, 'photo.lashing' => 201, 'dpl.store' => 403, 'dpl.void' => 403, 'photo.bongkar_mv' => 403, 'photo.ciqp' => 403],
            'non-PIC'               => ['mov.store' => 403, 'mov.update' => 403, 'mov.cancel' => 403, 'rpt.bongkar_mv' => 403, 'rpt.ciqp' => 403, 'photo.lashing' => 403, 'dpl.store' => 403, 'dpl.void' => 403, 'photo.bongkar_mv' => 403, 'photo.ciqp' => 403],
        ];

        $matrix = [];
        $storeCounter = 0;

        foreach ($actors as $label => $user) {
            $storeCounter++;
            $newBarge = Barge::create(['name' => "BG Store {$storeCounter}", 'capacity_ton' => 100, 'status' => 'active']);
            $cancelMov = $makeCancelTarget();

            // Pre-create a discharge log for void probe
            $seedLogRes = $this->actingAs($this->picAll, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/discharge-progress", [
                    'quantity' => 5,
                ])->assertCreated();
            $voidLogId = $seedLogRes->json('data.log.id');

            $row = [];
            $row['mov.store'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                    'barge_id' => $newBarge->id,
                ])->status();

            $row['mov.update'] = $this->actingAs($user, 'sanctum')
                ->patchJson("/api/v1/sessions/{$session->id}/movements/{$sharedBarge->id}", [
                    'movement_name' => $sharedBarge->movement_name,
                ])->status();

            $row['mov.cancel'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/movements/{$cancelMov->id}/cancel", [
                    'reason' => 'Matrix scope check',
                ])
                ->status();

            $row['rpt.bongkar_mv'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/report", [
                    'action_key' => 'bongkar_mv',
                    'fields'     => ['status_bongkar' => 'IN_PROGRESS'],
                ])->status();

            $row['rpt.ciqp'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/general-report", [
                    'action_key' => 'ciqp',
                    'fields'     => ['catatan_ciqp' => 'CIQP-TEST-99'],
                ])->status();

            $row['photo.lashing'] = $this->actingAs($user, 'sanctum')
                ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/report/photos", [
                    'field_key' => 'foto_lashing_tongkang',
                    'photo'     => UploadedFile::fake()->image('lashing.jpg'),
                ])->status();

            $row['dpl.store'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/discharge-progress", [
                    'quantity' => 10,
                ])->status();

            $row['dpl.void'] = $this->actingAs($user, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/discharge-progress/{$voidLogId}/void", [
                    'reason' => 'Matrix void test',
                ])->status();

            $row['photo.bongkar_mv'] = $this->actingAs($user, 'sanctum')
                ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$sharedBarge->id}/report/photos", [
                    'field_key' => 'foto_progress_bongkar',
                    'photo'     => UploadedFile::fake()->image('bongkar.jpg'),
                ])->status();

            $row['photo.ciqp'] = $this->actingAs($user, 'sanctum')
                ->post("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/general-report/photos", [
                    'field_key' => 'foto_ciqp_approval',
                    'photo'     => UploadedFile::fake()->image('ciqp.jpg'),
                ])->status();

            $matrix[$label] = $row;
            foreach ($expected[$label] as $ep => $expStatus) {
                if (is_array($expStatus)) {
                    $this->assertContains(
                        $row[$ep],
                        $expStatus,
                        "Scope [{$label}] on [{$ep}] expected HTTP in [" . implode(',', $expStatus) . "], got {$row[$ep]}"
                    );
                } else {
                    $this->assertSame(
                        $expStatus,
                        $row[$ep],
                        "Scope [{$label}] on [{$ep}] expected HTTP {$expStatus}, got {$row[$ep]}"
                    );
                }
            }
        }

        file_put_contents(
            '/tmp/stage3_scope_matrix.json',
            json_encode($matrix, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    public function test_point2_web_sesi_pekerja_discharge_progress_writes_quantity_logs_and_enforces_role(): void
    {
        [$session, $step1] = $this->createSession('ST3-WEB-DPL-01');

        PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara Web',
            'total_quantity'      => 200.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            ['barge_id' => $this->barge1->id, 'allocated_quantity' => 200, 'allocated_unit' => 'MT'],
            $this->superAdmin->id
        );

        $webUrl = "/sesi-pekerja/{$session->id}/stages/{$step1->id}/movements/{$barge->id}/discharge-progress";

        // Staff and field-worker rejected 403 on Web admin route
        $this->actingAs($this->staff)->post($webUrl, ['quantity' => 50])->assertForbidden();
        $this->actingAs($this->picAll)->post($webUrl, ['quantity' => 50])->assertForbidden();

        // Super Admin succeeds -> writes into quantity_logs and updates packing-list-progress
        $this->actingAs($this->superAdmin)
            ->post($webUrl, ['quantity' => 80, 'notes' => 'Dicatat via Web Admin'])
            ->assertRedirect("/sesi-pekerja/{$session->id}");

        $this->assertSame(1, QuantityLog::where('shipping_session_id', $session->id)->where('action_key', 'bongkar_mv')->count());

        $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->assertJsonPath('data.overall.percentage', 40)
            ->assertJsonPath('data.movements.0.reported_quantity', 80)
            ->assertJsonPath('data.movements.0.progress_percent', 40);
    }

    public function test_point4_active_database_connection_is_lms_db_testing(): void
    {
        $dbName = DB::connection()->getDatabaseName();
        fwrite(STDOUT, "\n[STAGE3 DB PROOF] DB::connection()->getDatabaseName() = {$dbName}\n");
        $this->assertSame('lms_db_testing', $dbName);
    }

    public function test_point5_manual_measure_type_override_kg_as_count_preserved_across_document_sync(): void
    {
        [$session, $step1] = $this->createSession('ST3-OVERRIDE-KG-01');

        $plType = DocumentType::firstOrCreate(['name' => 'Packing List']);
        $doc = Document::create([
            'shipping_session_id' => $session->id,
            'customer_id'         => $this->customer->id,
            'assignment_no_ref'   => $session->assignment_no,
            'document_type_id'    => $plType->id,
            'file_name'           => 'pl-kg.pdf',
            'file_path'           => 'documents/pl-kg.pdf',
            'uploaded_by'         => $this->superAdmin->id,
            'status'              => 'VERIFIED',
            'document_data'       => [
                'cargoDetail' => [
                    [
                        'descriptionOfGoods'   => 'Tabung Khusus 50KG',
                        'quantityOfGoods'      => 10,
                        'goodsUnitMeasurement' => 'KG',
                    ],
                ],
            ],
        ]);

        // Initial sync: KG is in bulk_units -> auto-inferred as BULK
        app(PackingListProgressService::class)->syncFromDocument($session, $doc);
        $item = PackingListItem::where('shipping_session_id', $session->id)->firstOrFail();
        $this->assertSame(PackingListItem::MEASURE_BULK, $item->measure_type);
        $this->assertFalse((bool) $item->measure_type_override);

        // Field-worker cannot override (403)
        $this->actingAs($this->picAll, 'sanctum')
            ->patchJson("/api/v1/sessions/{$session->id}/packing-list-items/{$item->id}/measure-type", [
                'measure_type' => 'COUNT',
            ])
            ->assertForbidden();

        // Supervisor overrides KG item to COUNT
        $this->actingAs($this->supervisor, 'sanctum')
            ->patchJson("/api/v1/sessions/{$session->id}/packing-list-items/{$item->id}/measure-type", [
                'measure_type' => 'COUNT',
            ])
            ->assertOk()
            ->assertJsonPath('data.measure_type', 'COUNT')
            ->assertJsonPath('data.measure_type_override', true);

        // Re-sync from document -> manual override COUNT MUST NOT be overwritten back to BULK!
        app(PackingListProgressService::class)->syncFromDocument($session, $doc);
        $item->refresh();
        $this->assertSame(PackingListItem::MEASURE_COUNT, $item->measure_type);
        $this->assertTrue((bool) $item->measure_type_override);

        // Validation now enforces COUNT (rejects decimal 1.5, accepts integer 2)
        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            ['barge_id' => $this->barge1->id],
            $this->picAll->id
        );
        CiqpRecord::updateOrCreate(['movement_id' => $barge->id], [
            'shipping_session_id' => $session->id,
            'ciqp_number'         => 'CIQP-KG-01',
            'status'              => 'CLEARED',
            'approval_photo_url'  => 'https://example.test/ciqp.jpg',
        ]);

        $this->actingAs($this->picAll, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/report", [
                'action_key' => 'bongkar_mv',
                'fields'     => [
                    'packing_list_item_id' => $item->id,
                    'jumlah_dipindah_sesi' => 1.5,
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_COUNT_QUANTITY');

        $this->actingAs($this->picAll, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/report", [
                'action_key' => 'bongkar_mv',
                'fields'     => [
                    'packing_list_item_id' => $item->id,
                    'jumlah_dipindah_sesi' => 2,
                ],
            ])
            ->assertOk();
    }
}

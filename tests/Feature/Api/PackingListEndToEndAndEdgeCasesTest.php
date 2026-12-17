<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Barge;
use App\Models\Berth;
use App\Models\Checkpoint;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Driver;
use App\Models\Lashing;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\SessionCheckpoint;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\StorageLocation;
use App\Models\Truck;
use App\Models\User;
use App\Services\PackingListProgressService;
use App\Services\SessionCheckpointService;
use Database\Seeders\ReportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PackingListEndToEndAndEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $worker;
    private Customer $customer;
    private Barge $bargeMaster;
    private Truck $truckMaster;
    private Truck $truckMaster2;
    private Driver $driverMaster;
    private Berth $berthMaster;
    private StorageLocation $storageMaster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('lms_db_testing', DB::connection()->getDatabaseName());

        foreach (['super-admin', 'supervisor', 'staff', 'field-worker'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super-admin');

        $this->worker = User::factory()->create();
        $this->worker->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Uji E2E Packing List',
            'email'        => 'e2e@packinglist.test',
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

        $this->bargeMaster = Barge::create([
            'name'         => 'BG Nusantara E2E 01',
            'capacity_ton' => 100,
            'status'       => 'active',
        ]);
        $this->truckMaster = Truck::create([
            'license_plate' => 'KT 9001 E2E',
            'capacity_ton'  => 30,
            'status'        => 'active',
        ]);
        $this->truckMaster2 = Truck::create([
            'license_plate' => 'KT 9002 E2E',
            'capacity_ton'  => 30,
            'status'        => 'active',
        ]);
        $this->driverMaster = Driver::create([
            'name'   => 'Pak Budi E2E',
            'phone'  => '08123456789',
            'status' => 'active',
        ]);
        $this->berthMaster = Berth::create([
            'name'   => 'Dermaga Semayang E2E',
            'status' => 'active',
        ]);
        $this->storageMaster = StorageLocation::create([
            'name'   => 'Yard A1 E2E',
            'status' => 'active',
        ]);
    }

    private function createSessionWithCheckpoints(string $assignmentNo): array
    {
        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();

        $session = ShippingSession::create([
            'customer_id'           => $this->customer->id,
            'created_by'            => $this->superAdmin->id,
            'assignment_no'         => $assignmentNo,
            'cargo_name'            => 'Mixed Cargo E2E',
            'total_quantity'        => 106,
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
                'pic_user_id' => $this->worker->id,
                'status'      => SessionCheckpointStatus::IN_PROGRESS,
            ]);
            app(SessionCheckpointService::class)->assignCheckpoint($sc, (string) $this->worker->id, 'ALL', true);
        }

        return [$session, $steps[0], $steps[1], $steps[2], $steps[3]];
    }

    public function test_point4_e2e_packing_list_from_document_cargo_detail_across_all_stages_and_void(): void
    {
        [$session, $step1, $step2, $step3, $step4] = $this->createSessionWithCheckpoints('E2E-PL-DOC-001');

        // Confirm zero session_units exist
        $this->assertSame(0, SessionUnit::where('shipping_session_id', $session->id)->count());

        // Create Packing List Document with cargoDetail[]: 2 COUNT + 1 BULK
        $plType = DocumentType::firstOrCreate(['name' => 'Packing List']);
        $doc = Document::create([
            'shipping_session_id' => $session->id,
            'customer_id'         => $this->customer->id,
            'assignment_no_ref'   => $session->assignment_no,
            'document_type_id'    => $plType->id,
            'document_number'     => 'PL-E2E-001',
            'file_name'           => 'pl-e2e-001.pdf',
            'file_path'           => 'documents/pl-e2e-001.pdf',
            'uploaded_by'         => $this->superAdmin->id,
            'status'              => 'VERIFIED',
            'document_data'       => [
                'cargoDetail' => [
                    [
                        'description' => 'Excavator CAT 320',
                        'quantity'    => 4,
                        'unit'        => 'UNIT',
                    ],
                    [
                        'description' => 'Bulldozer D85',
                        'quantity'    => 2,
                        'unit'        => 'PCS',
                    ],
                    [
                        'description' => 'Batu Bara Thermal',
                        'quantity'    => 100.0,
                        'unit'        => 'MT',
                    ],
                ],
            ],
        ]);

        // Sync packing_list_items strictly from Document (NOT session_units)
        $syncResult = app(PackingListProgressService::class)->syncFromDocument($session, $doc);
        $this->assertSame(3, $syncResult['synced']);
        $this->assertSame(0, SessionUnit::where('shipping_session_id', $session->id)->count());

        $items = PackingListItem::where('shipping_session_id', $session->id)->orderBy('line_no')->get();
        $this->assertCount(3, $items);
        $this->assertSame($doc->id, $items[0]->source_document_id);
        $this->assertSame(PackingListItem::MEASURE_COUNT, $items[0]->measure_type);
        $this->assertSame(PackingListItem::MEASURE_COUNT, $items[1]->measure_type);
        $this->assertSame(PackingListItem::MEASURE_BULK, $items[2]->measure_type);

        [$excavator, $dozer, $coal] = [$items[0], $items[1], $items[2]];

        // 1. Add Tongkang in Step 1 with allocation (100 MT) + verify Lashing auto-created
        $bargeRes = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'barge_id'           => $this->bargeMaster->id,
                'movement_name'      => 'BG Nusantara E2E 01',
                'allocated_quantity' => 100,
                'allocated_unit'     => 'MT',
                'client_event_id'    => 'e2e-mov-barge-1',
            ]);
        $bargeRes->assertCreated();
        $bargeId = $bargeRes->json('data.id');
        $this->assertTrue(Lashing::where('movement_id', $bargeId)->exists(), 'Tongkang wajib auto-create lashing.');

        // Clear CIQP gate on barge so Step 1 bongkar_mv is allowed
        CiqpRecord::updateOrCreate(
            ['movement_id' => $bargeId],
            [
                'shipping_session_id' => $session->id,
                'ciqp_number'         => 'CIQP-E2E-01',
                'status'              => 'CLEARED',
                'approval_photo_url'  => 'https://example.test/ciqp.jpg',
            ]
        );

        // Step 1 reports (bongkar_mv): 4 Excavator (100%), 2 Bulldozer (100%), 100 MT Coal (100%)
        $lastStep1Close = null;
        foreach ([
            [$excavator->id, 4, 'e2e-s1-exc'],
            [$dozer->id, 2, 'e2e-s1-doz'],
            [$coal->id, 100.0, 'e2e-s1-coal'],
        ] as [$itemId, $qty, $eventId]) {
            $dsId = $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions", [
                    'client_event_id' => $eventId,
                    'items'           => [[
                        'packing_list_item_id' => $itemId,
                        'quantity'             => $qty,
                    ]],
                ])
                ->assertCreated()
                ->json('data.id');
            $lastStep1Close = $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions/{$dsId}/close", [
                    'base_version' => 1,
                ])
                ->assertOk();
        }
        $lastStep1Close->assertJsonPath('bongkar_status', 'FINISHED');
        $p1 = $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        // Step 2 reports (discharge_port): 4 Excavator, 1 Bulldozer (50%), 99.6 MT Coal (99.6% -> within 0.5% tolerance!)
        foreach ([
            [$excavator->id, 4, 'e2e-s2-exc'],
            [$dozer->id, 1, 'e2e-s2-doz'],
            [$coal->id, 99.6, 'e2e-s2-coal'],
        ] as [$itemId, $qty, $eventId]) {
            $dsId = $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/discharge-sessions", [
                    'client_event_id' => $eventId,
                    'items'           => [[
                        'packing_list_item_id' => $itemId,
                        'quantity'             => $qty,
                    ]],
                ])
                ->assertCreated()
                ->json('data.id');
            $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/discharge-sessions/{$dsId}/close", [
                    'base_version' => 1,
                ])
                ->assertOk();
        }
        $p2 = $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        // 2. Add Truck in Step 3 linked to parent Tongkang + verify Lashing auto-created
        $truckRes = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'truck_id'           => $this->truckMaster->id,
                'parent_movement_id' => $bargeId,
                'movement_name'      => 'KT 9001 E2E',
                'client_event_id'    => 'e2e-mov-truck-1',
            ]);
        $truckRes->assertCreated();
        $truckId = $truckRes->json('data.id');
        $this->assertTrue(Lashing::where('movement_id', $truckId)->exists(), 'Truk wajib auto-create lashing.');

        // Step 3 reports (muat_barang): 4 Excavator, 2 Bulldozer (exceeds Step 2's 1 -> warning!), 99.6 MT Coal
        foreach ([
            [$excavator->id, 4, 'e2e-s3-exc'],
            [$dozer->id, 2, 'e2e-s3-doz'],
            [$coal->id, 99.6, 'e2e-s3-coal'],
        ] as [$itemId, $qty, $eventId]) {
            $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckId}/report", [
                    'action_key'      => 'muat_barang',
                    'client_event_id' => $eventId,
                    'fields'          => [
                        'packing_list_item_id' => $itemId,
                        'quantity_moved'       => $qty,
                    ],
                ])
                ->assertOk();
        }
        $p3 = $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        // Step 4 reports (penerimaan_site): 4 Excavator, 2 Bulldozer, 102.0 MT Coal (>100% + exceeds Step 3's 99.6!)
        foreach ([
            [$excavator->id, 4, 'e2e-s4-exc'],
            [$dozer->id, 2, 'e2e-s4-doz'],
            [$coal->id, 102.0, 'e2e-s4-coal'],
        ] as [$itemId, $qty, $eventId]) {
            $this->actingAs($this->worker, 'sanctum')
                ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/movements/{$truckId}/report", [
                    'action_key'      => 'penerimaan_site',
                    'client_event_id' => $eventId,
                    'fields'          => [
                        'packing_list_item_id' => $itemId,
                        'jumlah_diterima'      => $qty,
                    ],
                ])
                ->assertOk();
        }
        $p4BeforeVoid = $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        // Void the 102.0 MT Coal log in Step 4 and record corrected 99.6 MT (within 0.5% tolerance)
        $coalLogStep4 = QuantityLog::where('shipping_session_id', $session->id)
            ->where('session_checkpoint_id', $step4->id)
            ->where('packing_list_item_id', $coal->id)
            ->whereNull('voided_at')
            ->firstOrFail();

        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/movements/{$truckId}/report", [
                'action_key'      => 'penerimaan_site',
                'client_event_id' => 'e2e-s4-coal-corrected',
                'fields'          => [
                    'packing_list_item_id' => $coal->id,
                    'jumlah_diterima'      => 99.6,
                ],
            ])
            ->assertOk();

        $coalLogStep4->refresh();
        $this->assertNotNull($coalLogStep4->voided_at, 'Catatan lama 102.0 MT harus ter-void, bukan dihapus/di-overwrite.');

        $p4AfterVoid = $this->actingAs($this->worker, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/packing-list-progress")
            ->assertOk()
            ->json('data');

        // Assertions on key business formulas (incl. Stage 3 unit-matched per-movement progress!)
        $this->assertSame('mixed_unit_average', $p1['overall']['calculation_mode']);
        $this->assertEquals(100.0, $p1['overall']['percentage']);
        $this->assertEquals(100.0, $p1['movements'][0]['reported_quantity']);
        $this->assertEquals(100.0, $p1['movements'][0]['progress_percent']);
        $this->assertCount(3, $p1['movements'][0]['reported_by_unit']);
        $this->assertTrue($p2['items'][2]['is_within_tolerance']);
        $this->assertSame('Selesai (dalam toleransi)', $p2['items'][2]['status_badge']);
        $this->assertTrue($p3['items'][1]['exceeds_previous_step']);
        $this->assertEquals(99.6, $p3['movements'][0]['parent_trucks_reported_quantity']);
        $this->assertEquals(99.6, $p3['movements'][0]['parent_progress_percent']);
        $this->assertTrue($p4BeforeVoid['items'][2]['is_over_100']);
        $this->assertEquals(102.0, $p4BeforeVoid['movements'][0]['parent_progress_percent']);
        $this->assertFalse($p4BeforeVoid['movements'][0]['exceeds_allocated_quantity']);
        $this->assertTrue($p4AfterVoid['items'][2]['is_within_tolerance']);
        $this->assertEquals(99.6, $p4AfterVoid['movements'][0]['parent_progress_percent']);
        $this->assertFalse($p4AfterVoid['movements'][0]['exceeds_allocated_quantity']);
        $this->assertEquals(99.87, $p4AfterVoid['overall']['percentage']); // (100 + 100 + 99.6) / 3 = 99.87%

        // Write real JSON outputs to temp file for audit report inspection
        file_put_contents(
            '/tmp/e2e_packing_list_progress_output.json',
            json_encode([
                'step_1'             => $p1,
                'step_2'             => $p2,
                'step_3'             => $p3,
                'step_4_before_void' => $p4BeforeVoid,
                'step_4_after_void'  => $p4AfterVoid,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );
    }

    public function test_point5_session_without_packing_list_items_can_complete_all_four_steps(): void
    {
        [$session, $step1, $step2, $step3, $step4] = $this->createSessionWithCheckpoints('NO-PL-SESSION-001');
        $this->assertSame(0, PackingListItem::where('shipping_session_id', $session->id)->count());

        // Create barge on Step 1 & truck on Step 3
        $bargeId = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'barge_id' => $this->bargeMaster->id,
            ])
            ->assertCreated()
            ->json('data.id');

        CiqpRecord::updateOrCreate(
            ['movement_id' => $bargeId],
            [
                'shipping_session_id' => $session->id,
                'ciqp_number'         => 'CIQP-NOPL-01',
                'status'              => 'CLEARED',
                'approval_photo_url'  => 'https://example.test/ciqp.jpg',
            ]
        );

        // Helper to attach all required movement-scoped photos except foto_tiket_timbang
        $attachRequiredPhotos = function (Report $report, SessionCheckpoint $sc): void {
            $slots = collect($sc->template_snapshot['photo_slots'] ?? [])
                ->where('required', true)
                ->filter(fn ($ps) => ($ps['scope'] ?? 'MOVEMENT') !== 'CHECKPOINT');
            foreach ($slots as $ps) {
                ReportPhoto::create([
                    'report_id' => $report->id,
                    'field_key' => $ps['field_key'],
                    'photo_url' => 'https://example.test/' . $ps['field_key'] . '.jpg',
                    'taken_at'  => now(),
                ]);
            }
        };

        // Step 1: Fill only non-packing-list required fields (NO packing_list_item, NO jumlah_dipindah_sesi)
        $r1 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'nama_tongkang'      => $this->bargeMaster->name,
                    'kapasitas_tongkang' => '100',
                    'satuan'             => 'UNIT',
                    'sandar_longside'    => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                    'equipment_selected' => [],
                    'barge_cast_off'     => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                ],
            ]);
        $this->assertSame(200, $r1->status(), $r1->getContent());
        $ds1 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions", [
                'action_key' => 'bongkar_mv',
                'client_event_id' => 'ds-e2e-step1-1',
            ])->assertCreated()->json('data.id');
        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions/{$ds1}/close", [
                'base_version' => 1,
            ])->assertOk();
        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions/finish-bongkar", [
                'action_key' => 'bongkar_mv',
            ])->assertOk();
        $rep1 = Report::where('session_checkpoint_id', $step1->id)->where('movement_id', $bargeId)->firstOrFail();
        $attachRequiredPhotos($rep1, $step1);
        $c1 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/report/complete");
        $this->assertSame(200, $c1->status(), $c1->getContent());

        // Step 2: Fill only non-packing-list required fields (NO packing_list_item, NO jumlah_didischarge_sesi)
        $r2 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'dermaga_pelindo'       => $this->berthMaster->name,
                    'jadwal_sandar_pelindo' => now()->toDateTimeString(),
                    'waktu_sandar'          => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                    'lokasi_storage'        => $this->storageMaster->name,
                ],
            ]);
        $this->assertSame(200, $r2->status(), $r2->getContent());
        $ds2 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/discharge-sessions", [
                'action_key' => 'discharge_port',
                'client_event_id' => 'ds-e2e-step2-1',
            ])->assertCreated()->json('data.id');
        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/discharge-sessions/{$ds2}/close", [
                'base_version' => 1,
            ])->assertOk();
        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/discharge-sessions/finish-bongkar", [
                'action_key' => 'discharge_port',
            ])->assertOk();
        $rep2 = Report::where('session_checkpoint_id', $step2->id)->where('movement_id', $bargeId)->firstOrFail();
        $attachRequiredPhotos($rep2, $step2);
        $c2 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$bargeId}/report/complete");
        $this->assertSame(200, $c2->status(), $c2->getContent());

        // Step 3: Create truck & complete WITHOUT packing_list_item, quantity_moved, or foto_tiket_timbang
        $truckId = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'truck_id'           => $this->truckMaster->id,
                'parent_movement_id' => $bargeId,
            ])
            ->assertCreated()
            ->json('data.id');

        $r3 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'license_plate'  => $this->truckMaster->license_plate,
                    'driver_name'    => $this->driverMaster->name,
                    'truk_berangkat' => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                ],
            ]);
        $this->assertSame(200, $r3->status(), $r3->getContent());
        $rep3 = Report::where('session_checkpoint_id', $step3->id)->where('movement_id', $truckId)->firstOrFail();
        $attachRequiredPhotos($rep3, $step3);
        $c3 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckId}/report/complete");
        $this->assertSame(200, $c3->status(), $c3->getContent());

        // Step 4: Complete WITHOUT packing_list_item or jumlah_diterima
        $r4 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/movements/{$truckId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'nama_penerima_site' => 'Bapak Penerima Site',
                    'kondisi_barang'     => 'LENGKAP_DAN_BAIK',
                ],
            ]);
        $this->assertSame(200, $r4->status(), $r4->getContent());
        $rep4 = Report::where('session_checkpoint_id', $step4->id)->where('movement_id', $truckId)->firstOrFail();
        $attachRequiredPhotos($rep4, $step4);
        $c4 = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step4->id}/movements/{$truckId}/report/complete");
        $this->assertSame(200, $c4->status(), $c4->getContent());
    }

    public function test_point5_foto_tiket_timbang_required_only_for_bulk_and_not_for_count(): void
    {
        [$session, $step1, , $step3] = $this->createSessionWithCheckpoints('BULK-VS-COUNT-001');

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
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 50.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);
        $session->update(['cargo_type' => PackingListItem::MEASURE_BULK]);

        $bargeId = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'barge_id' => $this->bargeMaster->id,
            ])
            ->assertCreated()
            ->json('data.id');

        $attachBaseStep3Photos = function (Report $report, SessionCheckpoint $sc): void {
            $slots = collect($sc->template_snapshot['photo_slots'] ?? [])
                ->where('required', true)
                ->filter(fn ($ps) => ($ps['scope'] ?? 'MOVEMENT') !== 'CHECKPOINT');
            foreach ($slots as $ps) {
                ReportPhoto::create([
                    'report_id' => $report->id,
                    'field_key' => $ps['field_key'],
                    'photo_url' => 'https://example.test/' . $ps['field_key'] . '.jpg',
                    'taken_at'  => now(),
                ]);
            }
        };

        // Truck 1 carries COUNT item -> completes WITHOUT foto_tiket_timbang
        $truckCountId = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'truck_id'           => $this->truckMaster->id,
                'parent_movement_id' => $bargeId,
            ])
            ->assertCreated()
            ->json('data.id');

        $rCount = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckCountId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'license_plate'        => $this->truckMaster->license_plate,
                    'driver_name'          => $this->driverMaster->name,
                    'packing_list_item'    => $countItem->item_name,
                    'packing_list_item_id' => $countItem->id,
                    'quantity_moved'       => 1,
                    'truk_berangkat'       => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                ],
            ]);
        $this->assertSame(200, $rCount->status(), $rCount->getContent());
        $repCount = Report::where('session_checkpoint_id', $step3->id)->where('movement_id', $truckCountId)->firstOrFail();
        $attachBaseStep3Photos($repCount, $step3);
        $cCount = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckCountId}/report/complete");
        $this->assertSame(200, $cCount->status(), $cCount->getContent());

        // Truck 2 carries BULK item -> REJECTED without foto_tiket_timbang, ACCEPTED once uploaded
        $truckBulkId = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements", [
                'truck_id'           => $this->truckMaster2->id,
                'parent_movement_id' => $bargeId,
            ])
            ->assertCreated()
            ->json('data.id');

        $rBulk = $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report", [
                'latitude'  => -1.25,
                'longitude' => 116.83,
                'fields'    => [
                    'license_plate'        => $this->truckMaster2->license_plate,
                    'driver_name'          => $this->driverMaster->name,
                    'packing_list_item'    => $bulkItem->item_name,
                    'packing_list_item_id' => $bulkItem->id,
                    'quantity_moved'       => 25.5,
                    'truk_berangkat'       => ['checked' => true, 'timestamp' => now()->toIso8601String(), 'latitude' => -1.25, 'longitude' => 116.83],
                ],
            ]);
        $this->assertSame(200, $rBulk->status(), $rBulk->getContent());
        $repBulk = Report::where('session_checkpoint_id', $step3->id)->where('movement_id', $truckBulkId)->firstOrFail();
        $attachBaseStep3Photos($repBulk, $step3);

        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/complete")
            ->assertStatus(422)
            ->assertSee('Foto Tiket Timbang');

        ReportPhoto::create([
            'report_id' => $repBulk->id,
            'field_key' => 'foto_tiket_timbang',
            'photo_url' => 'https://example.test/tiket-timbang.jpg',
            'taken_at'  => now(),
        ]);

        $this->actingAs($this->worker, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step3->id}/movements/{$truckBulkId}/report/complete")
            ->assertOk();
    }
}

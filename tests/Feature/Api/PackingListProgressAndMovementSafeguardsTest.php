<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Barge;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\Truck;
use App\Models\User;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PackingListProgressAndMovementSafeguardsTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $supervisor;
    private User $picStep1;
    private User $picStep3;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private SessionCheckpoint $step3;
    private SessionCheckpoint $step4;
    private Barge $barge1;
    private Barge $barge2;
    private Truck $truck1;
    private Truck $truck2;
    private MovementService $movementService;
    private PackingListProgressService $progressService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            CheckpointSeeder::class,
            ReportTemplateSeeder::class,
        ]);

        $this->movementService = app(MovementService::class);
        $this->progressService = app(PackingListProgressService::class);

        $this->superAdmin = User::factory()->create(['status' => 'active']);
        $this->superAdmin->assignRole('super-admin');

        $this->supervisor = User::factory()->create(['status' => 'active']);
        $this->supervisor->assignRole('supervisor');

        $this->picStep1 = User::factory()->create(['status' => 'active']);
        $this->picStep1->assignRole('field-worker');

        $this->picStep3 = User::factory()->create(['status' => 'active']);
        $this->picStep3->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Uji Logistik',
            'address'      => 'Balikpapan',
            'phone'        => '08123456789',
            'email'        => 'uji@logistik.test',
        ]);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-PL-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Batu Bara Thermal',
            'total_quantity' => 1000.00,
            'unit'           => 'MT',
            'cargo_type'     => 'BULK',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->picStep1->id,
        ]);

        $cps = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->values();

        [$this->step1, $this->step2, $this->step3, $this->step4] = [$cps[0], $cps[1], $cps[2], $cps[3]];

        foreach ([$this->step1, $this->step2] as $stg) {
            $stg->update(['pic_user_id' => $this->picStep1->id]);
            SessionCheckpointPic::firstOrCreate(
                ['session_checkpoint_id' => $stg->id, 'user_id' => $this->picStep1->id],
                ['responsibility_scope' => 'ALL', 'is_primary' => true, 'assigned_at' => now()]
            );
        }

        foreach ([$this->step3, $this->step4] as $stg) {
            $stg->update(['pic_user_id' => $this->picStep3->id]);
            SessionCheckpointPic::firstOrCreate(
                ['session_checkpoint_id' => $stg->id, 'user_id' => $this->picStep3->id],
                ['responsibility_scope' => 'ALL', 'is_primary' => true, 'assigned_at' => now()]
            );
        }

        $this->barge1 = Barge::create(['name' => 'BG Prima 01', 'capacity_ton' => 600, 'status' => 'active']);
        $this->barge2 = Barge::create(['name' => 'BG Prima 02', 'capacity_ton' => 600, 'status' => 'active']);
        $this->truck1 = Truck::create(['license_plate' => 'KT 1001 AA', 'capacity_ton' => 30, 'status' => 'active']);
        $this->truck2 = Truck::create(['license_plate' => 'KT 1002 AA', 'capacity_ton' => 30, 'status' => 'active']);
    }

    public function test_count_and_bulk_validation_immutable_logs_tolerance_and_over_100_percent(): void
    {
        // 1. COUNT item rejects decimal and accepts integer
        $countItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator CAT 320',
            'total_quantity'      => 2.000,
            'unit'                => 'UNIT',
            'measure_type'        => 'COUNT',
            'is_active'           => true,
        ]);

        // 2. BULK item allows decimal (mixed unit session!)
        $bulkItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 2,
            'item_name'           => 'Batu Bara Thermal',
            'total_quantity'      => 1000.000,
            'unit'                => 'MT',
            'measure_type'        => 'BULK',
            'is_active'           => true,
        ]);

        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge1->id, 'allocated_quantity' => 1000],
            $this->picStep1->id
        );
        // Clear CIQP gate for bongkar_mv
        $tongkang->ciqpRecord()->update(['status' => 'CLEARED']);

        Sanctum::actingAs($this->picStep1);

        // Missing packing_list_item when >1 items -> 422
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['jumlah_dipindah_sesi' => 1],
        ])->assertStatus(422);

        // Decimal on COUNT item -> 422
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => [
                'packing_list_item_id' => $countItem->id,
                'jumlah_dipindah_sesi' => 1.5,
            ],
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_COUNT_QUANTITY');

        // Valid COUNT integer (3 units out of 2 -> 150% over 100%, shown as-is with warning!)
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key'      => 'bongkar_mv',
            'client_event_id' => 'evt-count-1',
            'fields'          => [
                'packing_list_item_id' => $countItem->id,
                'jumlah_dipindah_sesi' => 3,
            ],
        ])->assertStatus(200);

        // Valid BULK decimal (995.5 MT out of 1000 -> 99.55% >= 99.5% -> Selesai dalam toleransi!)
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key'      => 'bongkar_mv',
            'client_event_id' => 'evt-bulk-1',
            'fields'          => [
                'packing_list_item_id' => $bulkItem->id,
                'jumlah_dipindah_sesi' => 995.5,
            ],
        ])->assertStatus(200);

        // Correction on BULK item -> voids old row and inserts new row (immutable!)
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key'      => 'bongkar_mv',
            'client_event_id' => 'evt-bulk-2',
            'fields'          => [
                'packing_list_item_id' => $bulkItem->id,
                'jumlah_dipindah_sesi' => 996.0,
            ],
        ])->assertStatus(200);

        $this->assertEquals(1, QuantityLog::where('client_event_id', 'evt-bulk-1')->whereNotNull('voided_at')->count());
        $this->assertEquals(1, QuantityLog::where('client_event_id', 'evt-bulk-2')->whereNull('voided_at')->count());

        // Check GET packing-list-progress formulas (mixed units, over 100%, tolerance)
        $resp = $this->getJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/packing-list-progress");
        $resp->assertStatus(200)
            ->assertJsonPath('data.overall.calculation_mode', 'mixed_unit_average')
            // COUNT item capped at 100 + BULK item 99.6 => avg = 99.8%
            ->assertJsonPath('data.overall.percentage', 99.8)
            ->assertJsonPath('data.items.0.percentage', 150)
            ->assertJsonPath('data.items.0.is_over_100', true)
            ->assertJsonPath('data.items.0.remaining_quantity', 0)
            ->assertJsonPath('data.items.1.percentage', 99.6)
            ->assertJsonPath('data.items.1.is_within_tolerance', true)
            ->assertJsonPath('data.items.1.status_badge', 'Selesai (dalam toleransi)');
    }

    public function test_truck_progress_against_parent_tongkang_and_cross_step_warning(): void
    {
        $bulkItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 1000.000,
            'unit'                => 'MT',
            'measure_type'        => 'BULK',
            'is_active'           => true,
        ]);

        // Step 1 Tongkang with allocation 500 MT, reports 100 MT at Step 1 & Step 2
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge1->id, 'allocated_quantity' => 500],
            $this->picStep1->id
        );
        $tongkang->ciqpRecord()->update(['status' => 'CLEARED']);

        Sanctum::actingAs($this->picStep1);
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang->id}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['jumlah_dipindah_sesi' => 100],
        ])->assertStatus(200);

        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step2->id}/movements/{$tongkang->id}/report", [
            'action_key' => 'discharge_port',
            'fields'     => ['jumlah_didischarge_sesi' => 100],
        ])->assertStatus(200);

        // Step 3: Two trucks linked to parent Tongkang reporting 60 MT + 70 MT = 130 MT
        // 130 MT > Step 2's 100 MT -> triggers exceeds_previous_step warning (NOT rejected!)
        // Truck progress vs parent allocation = 130 / 500 = 26%
        $truckA = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            ['truck_id' => $this->truck1->id, 'parent_movement_id' => $tongkang->id],
            $this->picStep3->id
        );
        $truckB = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            ['truck_id' => $this->truck2->id, 'parent_movement_id' => $tongkang->id],
            $this->picStep3->id
        );

        Sanctum::actingAs($this->picStep3);
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$truckA->id}/report", [
            'action_key' => 'muat_barang',
            'fields'     => ['quantity_moved' => 60],
        ])->assertStatus(200);

        $warnResp = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/movements/{$truckB->id}/report", [
            'action_key' => 'muat_barang',
            'fields'     => ['quantity_moved' => 70],
        ]);
        $warnResp->assertStatus(200)
            ->assertJsonPath('warnings.0.code', 'exceeds_previous_step');

        $progressResp = $this->getJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step3->id}/packing-list-progress");
        $progressResp->assertStatus(200)
            ->assertJsonPath('data.items.0.exceeds_previous_step', true)
            ->assertJsonPath('data.movements.0.parent_allocated_quantity', 500)
            ->assertJsonPath('data.movements.0.parent_trucks_reported_quantity', 130)
            ->assertJsonPath('data.movements.0.parent_progress_percent', 26);

        // Step 4 penerimaan_site records jumlah_diterima
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step4->id}/movements/{$truckA->id}/report", [
            'action_key' => 'penerimaan_site',
            'fields'     => ['jumlah_diterima' => 59.5],
        ])->assertStatus(200);

        $step4Resp = $this->getJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step4->id}/packing-list-progress");
        $step4Resp->assertStatus(200)
            ->assertJsonPath('data.items.0.done_quantity', 59.5);
    }

    public function test_movement_safeguards_allocation_lock_duplicates_cancel_idempotency_and_activity_log(): void
    {
        PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara',
            'total_quantity'      => 500.000,
            'unit'                => 'MT',
            'measure_type'        => 'BULK',
            'is_active'           => true,
        ]);

        // 7i. PIC outside Step 1 (picStep3) is rejected 403 on Step 1 create
        Sanctum::actingAs($this->picStep3);
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements", [
            'barge_id' => $this->barge1->id,
        ])->assertStatus(403);

        // 7a. Allocation summary before create
        Sanctum::actingAs($this->picStep1);
        $this->getJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/allocation-summary")
            ->assertStatus(200)
            ->assertJsonPath('data.total_packing_list', 500)
            ->assertJsonPath('data.remaining_unallocated', 500);

        // 7b & 7h. Create Tongkang with over-remaining allocation (600 > 500 -> warning, not rejected) + client_event_id idempotency
        $createResp1 = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements", [
            'barge_id'           => $this->barge1->id,
            'allocated_quantity' => 600,
            'client_event_id'    => 'mov-evt-001',
        ]);
        $createResp1->assertStatus(201)
            ->assertJsonPath('warnings.0.code', 'allocation_exceeds_remaining');
        $createdId = $createResp1->json('data.id');

        // Replay with same client_event_id (even different HTTP key) -> returns exact same movement
        $createResp2 = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements", [
            'barge_id'           => $this->barge1->id,
            'allocated_quantity' => 600,
            'client_event_id'    => 'mov-evt-001',
        ]);
        $createResp2->assertStatus(201)
            ->assertJsonPath('data.id', $createdId);

        // 7f. Duplicate name case-insensitive rejected 422
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements", [
            'barge_id'      => $this->barge2->id,
            'movement_name' => 'bg prima 01',
        ])->assertStatus(422);

        // 7f. Similar name triggers warning (BG Prima 02 vs BG Prima 01)
        $similarResp = $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements", [
            'barge_id'      => $this->barge2->id,
            'movement_name' => 'BG Prima 02',
        ]);
        $similarResp->assertStatus(201);
        $warningCodes = collect($similarResp->json('warnings'))->pluck('code')->all();
        $this->assertContains('similar_movement_name', $warningCodes);
        $barge2Id = $similarResp->json('data.id');

        // 7g. Cancel unstarted movement succeeds & allows reusing its name
        $this->postJson("/api/v1/sessions/{$this->session->id}/movements/{$barge2Id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.status', MovementStatus::CANCELLED->value);

        // 7e. Activity log recorded on movement
        $this->assertTrue(
            Activity::where('subject_type', Movement::class)
                ->where('subject_id', $barge2Id)
                ->exists()
        );

        // 7d. Record quantity_log on barge1 -> locks allocated_quantity for field-worker (403)
        $barge1Mov = Movement::findOrFail($createdId);
        $barge1Mov->ciqpRecord()->update(['status' => 'CLEARED']);
        $this->postJson("/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$createdId}/report", [
            'action_key' => 'bongkar_mv',
            'fields'     => ['jumlah_dipindah_sesi' => 100],
        ])->assertStatus(200);

        // Field worker attempting to change allocated_quantity after log -> 403
        $this->patchJson("/api/v1/sessions/{$this->session->id}/movements/{$createdId}", [
            'movement_name'      => 'BG Prima 01',
            'allocated_quantity' => 700,
        ])->assertStatus(403);

        // Cancel movement with quantity_log -> rejected 422
        $this->postJson("/api/v1/sessions/{$this->session->id}/movements/{$createdId}/cancel")
            ->assertStatus(422);

        // Super admin CAN still update allocated_quantity
        Sanctum::actingAs($this->superAdmin);
        $this->patchJson("/api/v1/sessions/{$this->session->id}/movements/{$createdId}", [
            'movement_name'      => 'BG Prima 01',
            'allocated_quantity' => 750,
        ])->assertStatus(200)
            ->assertJsonPath('data.allocated_quantity', 750);
    }

    public function test_document_sync_deactivates_removed_item_with_logs_instead_of_deleting(): void
    {
        $plType = DocumentType::firstOrCreate(['name' => 'Packing List']);
        $doc = Document::create([
            'assignment_no_ref'   => $this->session->assignment_no,
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $this->session->id,
            'document_type_id'    => $plType->id,
            'document_data'       => [
                'cargoDetail' => [
                    ['descriptionOfGoods' => 'Excavator A', 'quantityOfGoods' => '2', 'goodsUnitMeasurement' => 'UNIT'],
                    ['descriptionOfGoods' => 'Crane B', 'quantityOfGoods' => '1', 'goodsUnitMeasurement' => 'UNIT'],
                ],
            ],
            'file_name'           => 'pl.pdf',
            'file_path'           => 'documents/pl.pdf',
            'status'              => 'VERIFIED',
            'uploaded_by'         => $this->superAdmin->id,
        ]);

        $sync1 = $this->progressService->syncFromDocument($this->session, $doc);
        $this->assertEquals(2, $sync1['synced']);

        $item2 = PackingListItem::where('shipping_session_id', $this->session->id)->where('line_no', 2)->firstOrFail();
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step1->id,
            'packing_list_item_id'  => $item2->id,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 1,
            'unit'                  => 'UNIT',
            'client_event_id'       => 'doc-sync-test-log',
            'reported_by'           => $this->picStep1->id,
            'reported_at'           => now(),
        ]);

        // Update document removing line 2 -> line 2 must be is_active=false, NOT deleted!
        $doc->update([
            'document_data' => [
                'cargoDetail' => [
                    ['descriptionOfGoods' => 'Excavator A Revised', 'quantityOfGoods' => '3', 'goodsUnitMeasurement' => 'UNIT'],
                ],
            ],
        ]);

        $sync2 = $this->progressService->syncFromDocument($this->session, $doc);
        $this->assertEquals(1, $sync2['synced']);
        $this->assertEquals(1, $sync2['deactivated']);

        $item2->refresh();
        $this->assertFalse($item2->is_active);
        $this->assertDatabaseHas('packing_list_items', ['id' => $item2->id, 'is_active' => false]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\DischargeProgressLog;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Lashing;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\MovementSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DischargeProgressConsolidationAndWebFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $supervisor;
    private User $staff;
    private User $primaryPic;
    private User $operationalPic;
    private Customer $customer;
    private Barge $bargeMaster;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('lms_db_testing', DB::connection()->getDatabaseName());

        foreach (['super-admin', 'supervisor', 'staff', 'field-worker'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create(['email' => 'superadmin@lms.local']);
        $this->superAdmin->assignRole('super-admin');

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');

        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');

        $this->primaryPic = User::factory()->create();
        $this->primaryPic->assignRole('field-worker');

        $this->operationalPic = User::factory()->create();
        $this->operationalPic->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Konsolidasi Logistik',
            'pic_name'     => 'Pak Direktur',
            'phone'        => '081234567890',
            'email'        => 'ops@konsolidasi.test',
            'address'      => 'Jl. Pelabuhan Semayang No. 1',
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
            'name'         => 'BG Konsolidasi 01',
            'capacity_ton' => 500,
            'status'       => 'active',
        ]);
    }

    private function createSession(string $assignmentNo): array
    {
        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();
        $session = ShippingSession::create([
            'customer_id'           => $this->customer->id,
            'created_by'            => $this->superAdmin->id,
            'assignment_no'         => $assignmentNo,
            'cargo_name'            => 'Batu Bara',
            'total_quantity'        => 1000,
            'unit'                  => 'MT',
            'cargo_type'            => PackingListItem::MEASURE_BULK,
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
                'pic_user_id' => $this->primaryPic->id,
                'status'      => SessionCheckpointStatus::IN_PROGRESS,
            ]);
            app(SessionCheckpointService::class)->assignCheckpoint($sc, (string) $this->primaryPic->id, 'ALL', true);
        }

        return [$session, $steps[0], $steps[1], $steps[2], $steps[3]];
    }

    public function test_point1_discharge_logger_raises_progress_card_supports_void_and_warnings(): void
    {
        [$session, $step1, $step2] = $this->createSession('CONSOL-001');

        $item = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara Thermal',
            'total_quantity'      => 1000.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            [
                'barge_id'           => $this->bargeMaster->id,
                'allocated_quantity' => 500,
                'allocated_unit'     => 'MT',
            ],
            $this->primaryPic->id
        );

        // Log 1 via discharge-progress endpoint (widget logger): 300 MT -> 30% on packing-list-progress
        $res1 = $this->actingAs($this->primaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress", [
                'quantity'             => 300,
                'notes'                => 'Shift pagi',
                'packing_list_item_id' => $item->id,
                'client_event_id'      => 'dpl-consol-1',
            ]);
        $res1->assertCreated()
            ->assertJsonPath('data.total_quantity', 300)
            ->assertJsonPath('data.warnings', []);

        $this->assertSame(1, QuantityLog::where('client_event_id', 'dpl-consol-1')->where('action_key', 'bongkar_mv')->count());
        $this->assertSame(0, DischargeProgressLog::where('client_event_id', 'dpl-consol-1')->count());

        $this->actingAs($this->primaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->assertJsonPath('data.overall.percentage', 30)
            ->assertJsonPath('data.items.0.done_quantity', 300)
            ->assertJsonPath('data.movements.0.reported_quantity', 300)
            ->assertJsonPath('data.movements.0.progress_percent', 60);

        // Log 2: 250 MT (cumulative 550 > allocated 500) -> 201 with exceeds_allocated_quantity warning (NOT 422)
        $res2 = $this->actingAs($this->primaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress", [
                'quantity'        => 250,
                'notes'           => 'Shift siang',
                'client_event_id' => 'dpl-consol-2',
            ]);
        $res2->assertCreated()
            ->assertJsonPath('data.total_quantity', 550)
            ->assertJsonPath('data.warnings.0.code', 'exceeds_allocated_quantity');
        $log2Id = $res2->json('data.log.id');

        $this->actingAs($this->primaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->assertJsonPath('data.overall.percentage', 55);

        // Void Log 2 -> drops progress card back from 55% to 30%
        $this->actingAs($this->primaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress/{$log2Id}/void", [
                'reason' => 'Salah input timbangan',
            ])
            ->assertOk()
            ->assertJsonPath('data.total_quantity', 300);

        $this->actingAs($this->primaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk()
            ->assertJsonPath('data.overall.percentage', 30);

        // Step 2 discharge_port: 350 MT (> Step 1's 300 MT) -> 201 with exceeds_previous_step warning
        $resStep2 = $this->actingAs($this->primaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step2->id}/movements/{$barge->id}/discharge-progress", [
                'quantity'        => 350,
                'client_event_id' => 'dpl-consol-s2',
            ]);
        $resStep2->assertCreated()
            ->assertJsonPath('data.log.action_key', 'discharge_port')
            ->assertJsonPath('data.warnings.0.code', 'exceeds_previous_step');
    }

    public function test_point1_session_without_packing_list_items_can_log_discharge_progress(): void
    {
        [$session, $step1] = $this->createSession('CONSOL-NOITEM-001');
        $this->assertSame(0, PackingListItem::where('shipping_session_id', $session->id)->count());

        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            ['barge_id' => $this->bargeMaster->id, 'allocated_quantity' => 200],
            $this->primaryPic->id
        );

        $this->actingAs($this->primaryPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress", [
                'quantity'        => 75.5,
                'notes'           => 'Sesi tanpa packing list',
                'client_event_id' => 'dpl-noitem-1',
            ])
            ->assertCreated()
            ->assertJsonPath('data.log.packing_list_item_id', null)
            ->assertJsonPath('data.total_quantity', 75.5);

        $this->actingAs($this->primaryPic, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$barge->id}/discharge-progress")
            ->assertOk()
            ->assertJsonPath('data.total_quantity', 75.5)
            ->assertJsonCount(1, 'data.logs');
    }

    public function test_point1_backfill_migration_is_idempotent_and_reversible_without_dropping_legacy_table(): void
    {
        [$session, $step1] = $this->createSession('CONSOL-BACKFILL-001');
        $barge = app(MovementService::class)->createMovement(
            $session,
            $step1,
            ['barge_id' => $this->bargeMaster->id],
            $this->primaryPic->id
        );
        $report = app(MovementService::class)->getOrCreateReportForMovement($session, $step1, $barge, $this->primaryPic->id);

        // Insert a legacy row directly into deprecated discharge_progress_logs
        $legacy = DischargeProgressLog::create([
            'shipping_session_id' => $session->id,
            'movement_id'         => $barge->id,
            'report_id'           => $report->id,
            'quantity'            => 123.45,
            'event_at'            => now(),
            'notes'               => 'Legacy row before consolidation',
            'created_by'          => $this->primaryPic->id,
            'client_event_id'     => 'legacy-dpl-evt-01',
        ]);

        $migration = require database_path('migrations/2026_12_06_000001_consolidate_discharge_progress_into_quantity_logs.php');

        // Run up() twice -> idempotent, exactly 1 row created in quantity_logs
        $migration->up();
        $migration->up();
        $this->assertSame(1, QuantityLog::where('client_event_id', 'legacy-dpl-evt-01')->count());
        $this->assertTrue(Schema::hasTable('discharge_progress_logs'), 'Legacy table must NOT be dropped.');

        // Run down() -> removes backfilled row, keeps legacy table, drops notes column
        $migration->down();
        $this->assertSame(0, QuantityLog::where('client_event_id', 'legacy-dpl-evt-01')->count());
        $this->assertTrue(Schema::hasTable('discharge_progress_logs'));
        $this->assertFalse(Schema::hasColumn('quantity_logs', 'notes'));

        // Re-apply up() -> restores cleanly
        $migration->up();
        $this->assertSame(1, QuantityLog::where('client_event_id', 'legacy-dpl-evt-01')->count());
        $this->assertTrue(Schema::hasColumn('quantity_logs', 'notes'));
        $this->assertSame('Legacy row before consolidation', QuantityLog::where('client_event_id', 'legacy-dpl-evt-01')->value('notes'));
        $this->assertNotNull($legacy->id);
    }

    public function test_point2_movement_seeder_creates_movements_via_service_with_lashings(): void
    {
        [$session] = $this->createSession('TRK-2024-001');

        (new MovementSeeder())->seedAll();

        $movements = Movement::whereHas('sessionCheckpoint', fn ($q) => $q->where('shipping_session_id', $session->id))->get();
        $this->assertCount(5, $movements, 'TRK-2024-001 harus memiliki 2 Tongkang + 3 Truk dari MovementSeeder.');

        foreach ($movements as $mov) {
            $this->assertTrue(
                Lashing::where('movement_id', $mov->id)->exists(),
                "Movement seeder '{$mov->movement_name}' wajib memiliki record lashing otomatis."
            );
        }

        // Running seeder a second time is idempotent (still 5 movements, 5 lashings)
        (new MovementSeeder())->seedAll();
        $this->assertSame(5, Movement::whereHas('sessionCheckpoint', fn ($q) => $q->where('shipping_session_id', $session->id))->count());
    }

    public function test_point5_real_web_submit_berkas_and_verifikasi_populates_packing_list_progress(): void
    {
        $docTypeNames = [
            'Bill of Lading',
            'Commercial Invoice',
            'Packing List',
            'Insurance',
            'Certificate of Origin',
        ];
        $docTypes = [];
        foreach ($docTypeNames as $name) {
            $docTypes[$name] = DocumentType::firstOrCreate(['name' => $name]);
        }

        // 1. Staff starts assignment via Web SubmitBerkas
        $startRes = $this->actingAs($this->staff)
            ->postJson('/submit-berkas/start')
            ->assertOk();
        $assignmentRef = $startRes->json('assignment_no_ref');
        $this->assertNotEmpty($assignmentRef);

        $cargoDetail = [
            [
                'descriptionOfGoods'   => 'Excavator CAT 320',
                'quantityOfGoods'      => 3,
                'goodsUnitMeasurement' => 'UNIT',
            ],
            [
                'descriptionOfGoods'   => 'Dump Truck HD465',
                'quantityOfGoods'      => 2,
                'goodsUnitMeasurement' => 'PCS',
            ],
            [
                'descriptionOfGoods'   => 'Batu Bara Thermal GAR 4200',
                'quantityOfGoods'      => 150.5,
                'goodsUnitMeasurement' => 'MT',
            ],
        ];

        // 2. Staff submits all 5 steps via POST /submit-berkas/step
        foreach ($docTypes as $name => $type) {
            $payloadData = ['documentDetail' => ['number' => 'DOC-' . Str::random(5)]];
            if ($name === 'Packing List') {
                $payloadData['cargoDetail'] = $cargoDetail;
            } elseif ($name === 'Commercial Invoice') {
                $payloadData['cargoDetail'] = $cargoDetail;
                $payloadData['totalQuantity'] = ['totalGoods' => 155.5, 'totalGoodsUnit' => 'MT'];
                $payloadData['transportDetail'] = ['portOfLoading' => 'Balikpapan', 'portOfDischarge' => 'Semayang'];
            }

            $this->actingAs($this->staff)
                ->postJson('/submit-berkas/step', [
                    'assignment_no_ref' => $assignmentRef,
                    'customer_id'       => $this->customer->id,
                    'document_type_id'  => (string) $type->id,
                    'document_data'     => $payloadData,
                ])
                ->assertOk();
        }

        // 3. Finalize SubmitBerkas
        $this->actingAs($this->staff)
            ->post("/submit-berkas/{$assignmentRef}/finalize")
            ->assertRedirect();

        // 4. Supervisor verifies all 5 documents via POST /verifikasi-berkas/{doc}/verify
        $docs = Document::where('assignment_no_ref', $assignmentRef)->get();
        $this->assertCount(5, $docs);
        foreach ($docs as $doc) {
            $this->actingAs($this->supervisor)
                ->post("/verifikasi-berkas/{$doc->id}/verify")
                ->assertRedirect();
        }

        // 5. Verify ShippingSession + PackingListItems created from Packing List doc and served on progress endpoint
        $session = ShippingSession::where('assignment_no', $assignmentRef)->firstOrFail();
        $plDoc = $docs->first(fn ($d) => $d->documentType->name === 'Packing List');

        $items = PackingListItem::where('shipping_session_id', $session->id)->orderBy('line_no')->get();
        $this->assertCount(3, $items);
        $this->assertSame($plDoc->id, $items[0]->source_document_id);
        $this->assertSame('COUNT', $items[0]->measure_type);
        $this->assertSame('COUNT', $items[1]->measure_type);
        $this->assertSame('BULK', $items[2]->measure_type);
        $this->assertEquals(150.5, (float) $items[2]->total_quantity);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $progressRes = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/packing-list-progress")
            ->assertOk();

        $progressRes->assertJsonCount(3, 'data.items')
            ->assertJsonPath('data.items.0.item_name', 'Excavator CAT 320')
            ->assertJsonPath('data.items.0.measure_type', 'COUNT')
            ->assertJsonPath('data.items.1.item_name', 'Dump Truck HD465')
            ->assertJsonPath('data.items.1.measure_type', 'COUNT')
            ->assertJsonPath('data.items.2.item_name', 'Batu Bara Thermal GAR 4200')
            ->assertJsonPath('data.items.2.measure_type', 'BULK');
    }

    public function test_point6_operational_scope_non_primary_pic_probe_on_bongkar_reports(): void
    {
        [$session, $step1] = $this->createSession('AUTH-SCOPE-OPERATIONAL-001');

        // Assign operationalPic as non-primary PIC with scope = OPERATIONAL
        app(SessionCheckpointService::class)->assignCheckpoint(
            $step1,
            (string) $this->operationalPic->id,
            'OPERATIONAL',
            false
        );

        // 1. Can OPERATIONAL non-primary PIC add Tongkang? (MovementApiController allows ['ALL', 'OPERATIONAL'])
        $createRes = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements", [
                'barge_id' => $this->bargeMaster->id,
            ]);
        $createRes->assertCreated();
        $bargeId = $createRes->json('data.id');

        CiqpRecord::updateOrCreate(
            ['movement_id' => $bargeId],
            [
                'shipping_session_id' => $session->id,
                'ciqp_number'         => 'CIQP-OP-01',
                'status'              => 'CLEARED',
                'approval_photo_url'  => 'https://example.test/ciqp.jpg',
            ]
        );

        // 2. With centralized PicScopePolicy, OPERATIONAL non-primary PIC IS allowed for bongkar_mv & discharge-progress,
        //    and DENIED (403 FORBIDDEN_SCOPE) for CIQP and LASHING.
        $reportRes = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-sessions", [
                'action_key'      => 'bongkar_mv',
                'client_event_id' => 'ds-probe-op-1',
            ]);

        $ciqpRes = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/general-report", [
                'action_key' => 'ciqp',
                'fields'     => ['catatan_ciqp' => 'CIQP-DENIED'],
            ]);

        // 3. Can OPERATIONAL non-primary PIC submit via POST .../discharge-progress?
        $dischargeRes = $this->actingAs($this->operationalPic, 'sanctum')
            ->postJson("/api/v1/sessions/{$session->id}/checkpoints/{$step1->id}/movements/{$bargeId}/discharge-progress", [
                'quantity' => 25,
                'notes'    => 'Probe by OPERATIONAL non-primary PIC',
            ]);

        $this->assertSame(201, $reportRes->status(), 'Centralized PicScopePolicy allows OPERATIONAL non-primary PIC on discharge-sessions.');
        $this->assertSame(403, $ciqpRes->status(), 'Centralized PicScopePolicy rejects OPERATIONAL non-primary PIC on CIQP.');
        $this->assertSame('FORBIDDEN_SCOPE', $ciqpRes->json('error_code'));
        $this->assertSame(201, $dischargeRes->status(), 'Centralized PicScopePolicy allows OPERATIONAL non-primary PIC on discharge-progress.');
    }
}

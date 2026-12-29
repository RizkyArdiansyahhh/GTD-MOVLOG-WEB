<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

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
use Tests\TestCase;

class PackingListMarksNumberTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $pic;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private DocumentType $packingListDocType;
    private PackingListProgressService $progressService;
    private MovementService $movementService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            CheckpointSeeder::class,
            ReportTemplateSeeder::class,
        ]);

        $this->progressService = app(PackingListProgressService::class);
        $this->movementService = app(MovementService::class);

        $this->superAdmin = User::factory()->create(['status' => 'active']);
        $this->superAdmin->assignRole('super-admin');

        $this->pic = User::factory()->create(['status' => 'active']);
        $this->pic->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Marks Uji',
            'address'      => 'Balikpapan',
            'phone'        => '08123456789',
            'email'        => 'marks@uji.test',
        ]);

        $this->packingListDocType = DocumentType::firstOrCreate([
            'name' => 'Packing List',
        ]);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-MK-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Heavy Equipment',
            'total_quantity' => 10.00,
            'unit'           => 'Unit',
            'cargo_type'     => 'COUNT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->pic->id,
        ]);

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->first();

        $this->step1->update(['pic_user_id' => $this->pic->id]);
        SessionCheckpointPic::firstOrCreate(
            ['session_checkpoint_id' => $this->step1->id, 'user_id' => $this->pic->id],
            ['responsibility_scope' => 'ALL', 'is_primary' => true, 'assigned_at' => now()]
        );
    }

    private function createPackingListDocument(array $cargoDetails): Document
    {
        return Document::create([
            'assignment_no_ref'   => $this->session->assignment_no,
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $this->session->id,
            'document_type_id'    => $this->packingListDocType->id,
            'uploaded_by'         => $this->superAdmin->id,
            'file_name'           => 'pl.pdf',
            'file_path'           => 'documents/pl.pdf',
            'status'              => 'VERIFIED',
            'document_data'       => [
                'cargoDetail' => $cargoDetails,
            ],
        ]);
    }

    public function test_sync_stores_marks_number_fixes_empty_string_fallback_and_preserves_count_unit(): void
    {
        $doc = $this->createPackingListDocument([
            // Case 1: COUNT item imported with CSV gross_weight mirror (PR #30 regression)
            [
                'marksNumber'            => 'MK-EXC-001',
                'descriptionOfGoods'     => 'Excavator PC200',
                'quantityOfPackage'      => '6',
                'packageUnitMeasurement' => 'Unit',
                'quantityOfGoods'        => '90000',
                'goodsUnitMeasurement'   => 'KGS',
                'goodsQuantities'        => [
                    ['type' => 'gross_weight', 'quantity' => '90000', 'unit' => 'KGS'],
                ],
            ],
            // Case 2: Empty-string quantityOfGoods must fall back to quantityOfPackage
            [
                'marksNumber'            => 'MK-BOX-002',
                'descriptionOfGoods'     => 'Sparepart Box',
                'quantityOfPackage'      => '12',
                'packageUnitMeasurement' => 'Box',
                'quantityOfGoods'        => '',
                'goodsUnitMeasurement'   => '',
            ],
            // Case 3: CSV import where packageUnitMeasurement is empty "" (only packageType set)
            //         and quantityOfGoods has gross_weight 30000 KGS -> must still track quantityOfPackage (1)
            [
                'marksNumber'            => 'WH-JSSF-024-004',
                'descriptionOfGoods'     => '散件',
                'quantityOfPackage'      => '1',
                'packageUnitMeasurement' => '',
                'packageType'            => '框架',
                'quantityOfGoods'        => '30000',
                'goodsUnitMeasurement'   => 'KGS',
            ],
            // Case 4: Bulk cargo with N/M placeholder -> marks_number null, tracked as BULK
            [
                'marksNumber'            => 'N/M',
                'descriptionOfGoods'     => 'Batu Bara Curah',
                'quantityOfPackage'      => '',
                'packageUnitMeasurement' => 'Bulk',
                'quantityOfGoods'        => '5000',
                'goodsUnitMeasurement'   => 'MT',
            ],
        ]);

        $syncResult = $this->progressService->syncFromDocument($this->session, $doc);

        $this->assertSame(4, $syncResult['synced']);
        $this->assertEmpty($syncResult['unparseable']);

        $items = PackingListItem::where('shipping_session_id', $this->session->id)
            ->orderBy('line_no')
            ->get();

        $this->assertCount(4, $items);

        // Item 1: COUNT Unit preserved instead of 90000 KGS BULK
        $this->assertSame('MK-EXC-001', $items[0]->marks_number);
        $this->assertSame('Excavator PC200', $items[0]->item_name);
        $this->assertEquals(6.0, (float) $items[0]->total_quantity);
        $this->assertSame('Unit', $items[0]->unit);
        $this->assertSame('COUNT', $items[0]->measure_type);

        // Item 2: empty-string quantityOfGoods fell back cleanly to 12 Box
        $this->assertSame('MK-BOX-002', $items[1]->marks_number);
        $this->assertSame('Sparepart Box', $items[1]->item_name);
        $this->assertEquals(12.0, (float) $items[1]->total_quantity);
        $this->assertSame('Box', $items[1]->unit);
        $this->assertSame('COUNT', $items[1]->measure_type);

        // Item 3: CSV import with empty packageUnitMeasurement uses quantityOfPackage (1 Unit/PKG), NOT 30000 KGS
        $this->assertSame('WH-JSSF-024-004', $items[2]->marks_number);
        $this->assertEquals(1.0, (float) $items[2]->total_quantity);
        $this->assertSame('Unit', $items[2]->unit);
        $this->assertSame('COUNT', $items[2]->measure_type);

        // Item 4: Bulk with N/M -> marks_number null, 5000 MT BULK
        $this->assertNull($items[3]->marks_number);
        $this->assertSame('Batu Bara Curah', $items[3]->item_name);
        $this->assertEquals(5000.0, (float) $items[3]->total_quantity);
        $this->assertSame('MT', $items[3]->unit);
        $this->assertSame('BULK', $items[3]->measure_type);
    }

    public function test_marks_number_is_exposed_in_api_progress_and_resolver(): void
    {
        $doc = $this->createPackingListDocument([
            [
                'marksNumber'            => 'MK-GEN-009',
                'descriptionOfGoods'     => 'Generator 500kVA',
                'quantityOfPackage'      => '2',
                'packageUnitMeasurement' => 'Unit',
                'quantityOfGoods'        => '4000',
                'goodsUnitMeasurement'   => 'KGS',
            ],
            [
                'marksNumber'            => '',
                'descriptionOfGoods'     => 'Pasir Silika',
                'quantityOfGoods'        => '250',
                'goodsUnitMeasurement'   => 'MT',
            ],
        ]);

        $this->progressService->syncFromDocument($this->session, $doc);

        // 1. MovementService listing includes marks_number & formatted label
        $list = $this->movementService->getPackingListItemsForSession($this->session);
        $this->assertCount(2, $list);
        $this->assertSame('MK-GEN-009', $list[0]['marks_number']);
        $this->assertSame('Generator 500kVA', $list[0]['raw_name']);
        $this->assertStringContainsString('MK-GEN-009', $list[0]['label']);
        $this->assertNull($list[1]['marks_number']);

        // 2. Resolver matches by marks_number directly and by formatted "marks — name"
        $activeItems = PackingListItem::where('shipping_session_id', $this->session->id)
            ->where('is_active', true)
            ->orderBy('line_no')
            ->get();

        $resolveMethod = new \ReflectionMethod($this->progressService, 'resolvePackingListItem');
        $resolveMethod->setAccessible(true);

        $resolvedByMarks = $resolveMethod->invoke($this->progressService, $activeItems, ['packing_list_item' => 'MK-GEN-009']);
        $this->assertNotNull($resolvedByMarks);
        $this->assertSame('Generator 500kVA', $resolvedByMarks->item_name);

        $resolvedByCombined = $resolveMethod->invoke(
            $this->progressService,
            $activeItems,
            ['packing_list_item' => 'MK-GEN-009 — Generator 500kVA (2 Unit)']
        );
        $this->assertNotNull($resolvedByCombined);
        $this->assertSame($resolvedByMarks->id, $resolvedByCombined->id);

        // 3. Progress and Allocation Summary expose marks_number
        $progress = $this->progressService->getCheckpointProgress($this->session, $this->step1);
        $this->assertSame('MK-GEN-009', $progress['items'][0]['marks_number']);
        $this->assertNull($progress['items'][1]['marks_number']);

        $allocation = $this->progressService->getAllocationSummary($this->session, $this->step1);
        $this->assertSame('MK-GEN-009', $allocation['items'][0]['marks_number']);

        // 4. API endpoints return marks_number
        Sanctum::actingAs($this->pic);
        $response = $this->getJson("/api/v1/sessions/{$this->session->id}/packing-list-items");
        $response->assertOk()
            ->assertJsonPath('data.0.marks_number', 'MK-GEN-009')
            ->assertJsonPath('data.0.raw_name', 'Generator 500kVA')
            ->assertJsonPath('data.0.unit', 'Unit')
            ->assertJsonPath('data.1.marks_number', null);

        $progressResponse = $this->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/packing-list-progress"
        );
        $progressResponse->assertOk()
            ->assertJsonPath('data.items.0.marks_number', 'MK-GEN-009')
            ->assertJsonPath('data.items.1.marks_number', null);
    }

    public function test_verifying_fifth_document_with_136_cargo_items_generates_session_without_varchar_overflow(): void
    {
        $assignmentNo = 'ASG-20261229-LARGE136';
        $cargoDetails = [];
        for ($i = 1; $i <= 136; $i++) {
            $cargoDetails[] = [
                'marksNumber'            => sprintf('MK-LOT-%03d', $i),
                'descriptionOfGoods'     => "消防水箱壳体及附件 Komponen Industri Paket #{$i}",
                'quantityOfPackage'      => '1',
                'packageUnitMeasurement' => 'Box',
                'quantityOfGoods'        => '1500',
                'goodsUnitMeasurement'   => 'KGS',
            ];
        }

        $docTypes = [
            'Bill of Lading',
            'Commercial Invoice',
            'Packing List',
            'Certificate of Origin',
            'Insurance',
        ];

        $docs = [];
        foreach ($docTypes as $idx => $name) {
            $type = DocumentType::firstOrCreate(['name' => $name]);
            $docs[] = Document::create([
                'assignment_no_ref' => $assignmentNo,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $type->id,
                'uploaded_by'       => $this->superAdmin->id,
                'file_name'         => Str::slug($name) . '.pdf',
                'file_path'         => 'documents/' . Str::slug($name) . '.pdf',
                'status'            => $idx < 4 ? 'VERIFIED' : 'PENDING',
                'document_data'     => [
                    'cargoDetail'     => $cargoDetails,
                    'totalQuantity'   => ['totalGoods' => 136, 'totalGoodsUnit' => 'Box'],
                    'transportDetail' => ['portOfLoading' => 'Tanjung Priok', 'portOfDischarge' => 'Balikpapan'],
                ],
            ]);
        }

        $fifthDoc = $docs[4];
        $supervisor = User::factory()->create(['status' => 'active']);
        $supervisor->assignRole('supervisor');

        $response = $this->actingAs($supervisor)
            ->postJson("/verifikasi-berkas/{$fifthDoc->id}/verify", ['notes' => 'Verified']);

        $response->assertOk();

        $createdSession = ShippingSession::where('assignment_no', $assignmentNo)->first();
        $this->assertNotNull($createdSession);
        $this->assertLessThanOrEqual(255, mb_strlen($createdSession->cargo_name));
        $this->assertStringContainsString('item lainnya', $createdSession->cargo_name);
        $this->assertSame(136, PackingListItem::where('shipping_session_id', $createdSession->id)->count());
        $this->assertSame('MK-LOT-001', PackingListItem::where('shipping_session_id', $createdSession->id)->orderBy('line_no')->first()->marks_number);
    }

    public function test_step2_checkpoint_progress_includes_per_movement_manifest_from_step1(): void
    {
        $doc = $this->createPackingListDocument([
            [
                'marksNumber'            => 'MK-A-001',
                'descriptionOfGoods'     => 'Box Alpha',
                'quantityOfPackage'      => '2',
                'packageUnitMeasurement' => 'Box',
            ],
            [
                'marksNumber'            => 'MK-B-002',
                'descriptionOfGoods'     => 'Box Beta',
                'quantityOfPackage'      => '2',
                'packageUnitMeasurement' => 'Box',
            ],
        ]);
        $this->progressService->syncFromDocument($this->session, $doc);

        $items = PackingListItem::where('shipping_session_id', $this->session->id)
            ->orderBy('line_no')
            ->get();
        [$itemA, $itemB] = [$items[0], $items[1]];

        $step2 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 2))
            ->firstOrFail();

        $bargeA = Barge::create(['name' => 'TB Alpha', 'capacity_ton' => 1000, 'status' => 'active']);
        $bargeB = Barge::create(['name' => 'TB Beta', 'capacity_ton' => 1000, 'status' => 'active']);

        $movA = $this->movementService->createMovement($this->session, $this->step1, ['barge_id' => $bargeA->id], $this->pic->id);
        $movB = $this->movementService->createMovement($this->session, $this->step1, ['barge_id' => $bargeB->id], $this->pic->id);

        // Step 1 finalized loads: movA carries 2x itemA, movB carries 2x itemB
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $movA->id,
            'packing_list_item_id'  => $itemA->id,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 2,
            'unit'                  => 'Box',
            'client_event_id'       => 'manifest-s1-a',
            'reported_by'           => $this->pic->id,
            'reported_at'           => now(),
        ]);
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $movB->id,
            'packing_list_item_id'  => $itemB->id,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 2,
            'unit'                  => 'Box',
            'client_event_id'       => 'manifest-s1-b',
            'reported_by'           => $this->pic->id,
            'reported_at'           => now(),
        ]);

        // Step 2: 1x itemA already discharged from movA
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $step2->id,
            'movement_id'           => $movA->id,
            'packing_list_item_id'  => $itemA->id,
            'action_key'            => 'discharge_port',
            'quantity'              => 1,
            'unit'                  => 'Box',
            'client_event_id'       => 'manifest-s2-a',
            'reported_by'           => $this->pic->id,
            'reported_at'           => now(),
        ]);

        $step1Progress = $this->progressService->getCheckpointProgress($this->session, $this->step1);
        $this->assertSame([], $step1Progress['movement_manifests']);

        $step2Progress = $this->progressService->getCheckpointProgress($this->session, $step2);
        $manifests = $step2Progress['movement_manifests'];

        $this->assertArrayHasKey((string) $movA->id, $manifests);
        $this->assertArrayHasKey((string) $itemA->id, $manifests[(string) $movA->id]);
        $this->assertArrayNotHasKey((string) $itemB->id, $manifests[(string) $movA->id]);
        $this->assertEquals(2.0, $manifests[(string) $movA->id][(string) $itemA->id]['loaded_quantity']);
        $this->assertEquals(1.0, $manifests[(string) $movA->id][(string) $itemA->id]['discharged_quantity']);
        $this->assertEquals(1.0, $manifests[(string) $movA->id][(string) $itemA->id]['remaining_quantity']);

        $this->assertArrayHasKey((string) $movB->id, $manifests);
        $this->assertArrayHasKey((string) $itemB->id, $manifests[(string) $movB->id]);
        $this->assertEquals(2.0, $manifests[(string) $movB->id][(string) $itemB->id]['remaining_quantity']);
    }
}

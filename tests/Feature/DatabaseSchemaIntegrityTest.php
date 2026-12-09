<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DatabaseSchemaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;
    private User $staff;
    private User $fieldWorker;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RoleSeeder::class,
            CheckpointSeeder::class,
            DocumentTypeSeeder::class,
            ReportTemplateSeeder::class,
            MasterDataSeeder::class,
        ]);

        $this->customer = Customer::create([
            'company_name' => 'PT Integritas Logistik Nusantara',
            'pic_name'     => 'Hendra Kusuma',
            'email'        => 'hendra@integritas.co.id',
            'phone'        => '081122334455',
        ]);

        $this->supervisor = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->supervisor->assignRole(UserRole::Supervisor->value);

        $this->staff = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->staff->assignRole(UserRole::Staff->value);

        $this->fieldWorker = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->fieldWorker->assignRole(UserRole::FieldWorker->value);
    }

    /**
     * TEST 1: Chronological Step 1 SOP — CIQP cleared in General Report BEFORE any Tongkang movement exists
     * persists cleanly (nullable movement_id), promotes to Tongkang #1, and propagates to Tongkang #2.
     */
    public function test_ciqp_clearance_before_barge_creation_persists_and_attaches_to_movements(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->staff->id,
            'assignment_no'  => 'ASG-CIQP-CHRONO-001',
            'cargo_name'     => 'Excavator Komatsu PC400',
            'total_quantity' => 2,
            'unit'           => 'UNIT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
            'pic_user_id' => $this->fieldWorker->id,
        ]);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $movementService = app(MovementService::class);

        // 1. Field worker clears CIQP & uploads approval photo BEFORE creating any Tongkang
        $movementService->saveGeneralCheckpointReportData(
            $session,
            $step1,
            ['status_ciqp' => 'CLEARED'],
            [
                [
                    'field_key' => 'foto_ciqp_approval',
                    'photo_url' => 'https://storage.local/photos/ciqp-pre-barge.jpg',
                ],
            ],
            $this->fieldWorker->id
        );

        $preBargeCiqp = CiqpRecord::where('session_checkpoint_id', $step1->id)->first();
        $this->assertNotNull($preBargeCiqp);
        $this->assertNull($preBargeCiqp->movement_id);
        $this->assertEquals('CLEARED', $preBargeCiqp->status);
        $this->assertEquals('https://storage.local/photos/ciqp-pre-barge.jpg', $preBargeCiqp->approval_photo_url);

        // 2. Field worker creates Tongkang #1 -> existing CLEARED CIQP attaches without resetting to PENDING
        $barge1 = Barge::where('status', 'active')->firstOrFail();
        $tongkang1 = $movementService->createMovement(
            $session,
            $step1,
            ['barge_id' => $barge1->id, 'allocated_quantity' => 1],
            $this->fieldWorker->id
        );

        $ciqp1 = CiqpRecord::where('movement_id', $tongkang1->id)->first();
        $this->assertNotNull($ciqp1);
        $this->assertEquals('CLEARED', $ciqp1->status);
        $this->assertEquals('https://storage.local/photos/ciqp-pre-barge.jpg', $ciqp1->approval_photo_url);

        // 3. Field worker creates Tongkang #2 -> inherits CLEARED status from checkpoint
        $barge2 = Barge::create([
            'name'         => 'BG Nusantara Kedua',
            'capacity_ton' => 5000,
            'status'       => 'active',
        ]);
        $tongkang2 = $movementService->createMovement(
            $session,
            $step1,
            ['barge_id' => $barge2->id, 'allocated_quantity' => 1],
            $this->fieldWorker->id
        );

        $ciqp2 = CiqpRecord::where('movement_id', $tongkang2->id)->first();
        $this->assertNotNull($ciqp2);
        $this->assertEquals('CLEARED', $ciqp2->status);
    }

    /**
     * TEST 2: Deleting a ShippingSession cascades general & movement reports cleanly (no chk_report_scope_and_target crash)
     * while preserving verified legal/customs Documents (shipping_session_id becomes NULL).
     */
    public function test_deleting_shipping_session_cascades_reports_and_preserves_verified_documents(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->staff->id,
            'assignment_no'  => 'ASG-SAFE-DEL-001',
            'cargo_name'     => 'Dump Truck HD785',
            'total_quantity' => 1,
            'unit'           => 'UNIT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
            'pic_user_id' => $this->fieldWorker->id,
        ]);

        $doc = Document::create([
            'assignment_no_ref'   => 'ASG-SAFE-DEL-001',
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $session->id,
            'document_type_id'    => 1,
            'document_data'       => ['documentDetail' => ['number' => 'BL-SAFE-001']],
            'file_name'           => 'bl_safe.pdf',
            'file_path'           => 'documents/ASG-SAFE-DEL-001/bl_safe.pdf',
            'status'              => DocumentStatus::VERIFIED,
            'uploaded_by'         => $this->staff->id,
            'verified_by'         => $this->supervisor->id,
            'verified_at'         => now(),
        ]);

        $step1 = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        // Create a CHECKPOINT-scoped general report (movement_id IS NULL)
        $generalReport = app(MovementService::class)->getOrCreateGeneralReport(
            $session,
            $step1,
            $this->fieldWorker->id
        );

        $this->assertDatabaseHas('reports', [
            'id'    => $generalReport->id,
            'scope' => 'CHECKPOINT',
        ]);

        // Deleting the session must NOT fail chk_report_scope_and_target and must NOT delete legal documents
        $session->delete();

        $this->assertDatabaseMissing('shipping_sessions', ['id' => $session->id]);
        $this->assertDatabaseMissing('reports', ['id' => $generalReport->id]);
        $this->assertDatabaseHas('documents', [
            'id'                  => $doc->id,
            'shipping_session_id' => null,
        ]);
    }

    /**
     * TEST 3: Verifying all 5 mandatory documents populates session_units and exposes real Packing List items to API.
     */
    public function test_verifying_five_documents_populates_session_units_and_packing_list_api(): void
    {
        $asg = 'ASG-FULL-VERIFY-001';
        $cargoDetail = [
            [
                'descriptionOfGoods'   => 'Caterpillar 320D Hydraulic Excavator',
                'brand'                => 'Caterpillar',
                'type'                 => 'Heavy Equipment',
                'quantityOfGoods'      => 2,
                'goodsUnitMeasurement' => 'UNIT',
            ],
            [
                'descriptionOfGoods'   => 'Spare Bucket Attachment',
                'brand'                => 'Caterpillar',
                'type'                 => 'Accessory',
                'quantityOfGoods'      => 4,
                'goodsUnitMeasurement' => 'PCS',
            ],
        ];

        for ($typeId = 1; $typeId <= 5; $typeId++) {
            $docData = ['documentDetail' => ['number' => "DOC-{$typeId}-001"]];
            if ($typeId === 2) {
                $docData['cargoDetail'] = $cargoDetail;
                $docData['totalQuantity'] = ['totalGoods' => 6, 'totalGoodsUnit' => 'UNIT'];
                $docData['transportDetail'] = [
                    'portOfLoading'   => 'Tanjung Priok',
                    'portOfDischarge' => 'Pelabuhan Semayang',
                ];
            } elseif ($typeId === 3) {
                $docData['cargoDetail'] = $cargoDetail;
            }

            $doc = Document::create([
                'assignment_no_ref' => $asg,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $typeId,
                'document_data'     => $docData,
                'file_name'         => "doc_{$typeId}.pdf",
                'file_path'         => "documents/{$asg}/doc_{$typeId}.pdf",
                'status'            => $typeId < 5 ? DocumentStatus::VERIFIED : DocumentStatus::PENDING,
                'uploaded_by'       => $this->staff->id,
                'verified_by'       => $typeId < 5 ? $this->supervisor->id : null,
                'verified_at'       => $typeId < 5 ? now() : null,
            ]);

            if ($typeId === 5) {
                $lastDoc = $doc;
            }
        }

        $this->actingAs($this->supervisor)
            ->post("/verifikasi-berkas/{$lastDoc->id}/verify", ['notes' => 'Complete set verified.'])
            ->assertRedirect();

        $session = ShippingSession::where('assignment_no', $asg)->firstOrFail();
        $units = SessionUnit::where('shipping_session_id', $session->id)->orderBy('unit_name')->get();

        $this->assertCount(2, $units);
        $this->assertEquals('Caterpillar 320D Hydraulic Excavator', $units[0]->unit_name);
        $this->assertEquals(2, $units[0]->quantity);

        Sanctum::actingAs($this->supervisor);
        $apiResponse = $this->getJson("/api/v1/sessions/{$session->id}/packing-list-items");
        $apiResponse->assertOk();
        $this->assertCount(2, $apiResponse->json('data'));
    }

    /**
     * TEST 4: Database default status on shipping_sessions matches ShippingSessionStatus::PENDING and ULID activity_log works.
     */
    public function test_shipping_session_db_default_status_and_ulid_activity_log_compatibility(): void
    {
        $rawId = (string) \Illuminate\Support\Str::ulid();

        DB::table('shipping_sessions')->insert([
            'id'             => $rawId,
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->staff->id,
            'assignment_no'  => 'ASG-DEFAULT-STATUS-001',
            'cargo_name'     => 'Generator Cummins',
            'total_quantity' => 1,
            'unit'           => 'UNIT',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $session = ShippingSession::findOrFail($rawId);
        $this->assertSame(ShippingSessionStatus::PENDING, $session->status);

        // Verify Spatie Activitylog handles 26-char ULID causer & subject without bigint cast failure
        activity()
            ->causedBy($this->supervisor)
            ->performedOn($session)
            ->log('Verified ULID compatibility on activity_log');

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $session->id,
            'causer_id'  => $this->supervisor->id,
        ]);
    }
}

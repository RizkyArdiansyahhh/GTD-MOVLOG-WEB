<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementType;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Lashing;
use App\Models\Movement;
use App\Models\Report;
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

class BusinessRuleGapsVerificationTest extends TestCase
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
    private \App\Models\Barge $barge;
    private \App\Models\Truck $truck;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Trans Nusantara Bahari',
            'pic_name'     => 'Ahmad Logistik',
            'email'        => 'ahmad@bahari.com',
            'phone'        => '081122334455',
        ]);

        $this->leadPic = User::factory()->create([
            'name'   => 'PIC Operasional',
            'email'  => 'pic.ops@lms.local',
            'status' => UserStatus::Active->value,
        ]);
        $this->leadPic->assignRole(UserRole::FieldWorker->value);

        $this->movementService = app(MovementService::class);
        $this->checkpointService = app(SessionCheckpointService::class);

        $this->barge = \App\Models\Barge::create([
            'name'         => 'Tongkang Bahari 01',
            'capacity_ton' => 1000.00,
            'status'       => 'active',
        ]);

        $this->truck = \App\Models\Truck::create([
            'license_plate' => 'B 8888 GTD',
            'vendor_name'   => 'PT Armada Bahari',
            'capacity_ton'  => 30.00,
            'status'        => 'active',
        ]);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->leadPic->id,
            'assignment_no'  => 'SES-GAP-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Batu Bara Bituminous',
            'total_quantity' => 1000.00,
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
    }

    /**
     * Priority 2 & 3: Tongkang auto-creates Lashing with checkpoint_sequence = 1 and CiqpRecord with PENDING status.
     */
    public function test_tongkang_auto_creates_lashing_sequence_1_and_ciqp_record(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 1000.00],
            $this->leadPic->id
        );

        // Verify Lashing
        $lashing = Lashing::where('movement_id', $tongkang->id)->first();
        $this->assertNotNull($lashing);
        $this->assertEquals(1, $lashing->checkpoint_sequence);
        $this->assertEquals('PENDING', $lashing->status);
        $this->assertEquals($tongkang->id, $lashing->movement_id);

        // Verify CIQP record
        $ciqp = CiqpRecord::where('movement_id', $tongkang->id)->first();
        $this->assertNotNull($ciqp);
        $this->assertEquals('PENDING', $ciqp->status);
        $this->assertEquals($this->step1->id, $ciqp->session_checkpoint_id);
    }

    /**
     * Priority 3: Truck movement auto-creates Lashing with checkpoint_sequence = 3 linked to the truck movement.
     */
    public function test_truck_auto_creates_lashing_sequence_3(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 1000.00],
            $this->leadPic->id
        );

        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->truck->id,
                'parent_movement_id' => $tongkang->id,
                'allocated_quantity' => 30.00,
            ],
            $this->leadPic->id
        );

        $lashing = Lashing::where('movement_id', $truck->id)->first();
        $this->assertNotNull($lashing);
        $this->assertEquals(3, $lashing->checkpoint_sequence);
        $this->assertEquals('PENDING', $lashing->status);
        $this->assertEquals($truck->id, $lashing->movement_id);

        // CIQP record should NOT be created for Truck
        $this->assertFalse(CiqpRecord::where('movement_id', $truck->id)->exists());
    }

    /**
     * Priority 3: Lashing creation is idempotent (no duplicates on retry or identical checks).
     */
    public function test_lashing_auto_create_is_idempotent(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $this->assertEquals(1, Lashing::where('movement_id', $tongkang->id)->count());

        // Call firstOrCreate explicitly to simulate idempotency guarantee
        Lashing::firstOrCreate(
            [
                'movement_id'         => $tongkang->id,
                'checkpoint_sequence' => 1,
            ],
            ['status' => 'PENDING']
        );

        $this->assertEquals(1, Lashing::where('movement_id', $tongkang->id)->count());
    }

    /**
     * Priority 2: CIQP source of truth is ciqp_records table.
     * Report values must not store duplicate authoritative CIQP status.
     * Approval photo updates ciqp_records.approval_photo_url.
     */
    public function test_ciqp_status_and_photo_sync_to_ciqp_records_without_duplicate_in_report_values(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        // 1. Submit report data with ciqp_status
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $tongkang,
            [
                'ciqp_status' => 'CLEARED',
            ],
            [],
            $this->leadPic->id,
            latitude: -1.26,
            longitude: 116.82,
            eventAt: Carbon::now()
        );

        // Verify ciqp_records is updated
        $ciqp = CiqpRecord::where('movement_id', $tongkang->id)->first();
        $this->assertNotNull($ciqp);
        $this->assertEquals('CLEARED', $ciqp->status);

        // Verify report_values does NOT duplicate authoritative ciqp_status
        $hasCiqpInReportValues = $report->reportValues()
            ->whereIn('field_key', ['ciqp_status', 'status_ciqp'])
            ->exists();
        $this->assertFalse($hasCiqpInReportValues, 'Authoritative CIQP status should not be duplicated in report_values');

        // 2. Upload CIQP approval photo
        $photoUrl = 'https://storage.local/photos/ciqp_approval_doc.jpg';
        $this->movementService->uploadReportPhoto(
            $this->session,
            $this->step1,
            $tongkang,
            'foto_ciqp_approval',
            $photoUrl,
            $this->leadPic->id
        );

        $ciqp->refresh();
        $this->assertEquals($photoUrl, $ciqp->approval_photo_url);
    }

    /**
     * Priority 3: Uploading lashing photo updates Lashing record to COMPLETED and stores photo_url and timestamp.
     */
    public function test_lashing_photo_upload_updates_lashing_record(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $lashing = Lashing::where('movement_id', $tongkang->id)->first();
        $this->assertEquals('PENDING', $lashing->status);

        $photoUrl = 'https://storage.local/photos/lashing_tongkang.jpg';
        $this->movementService->uploadReportPhoto(
            $this->session,
            $this->step1,
            $tongkang,
            'foto_lashing_tongkang',
            $photoUrl,
            $this->leadPic->id
        );

        $lashing->refresh();
        $this->assertEquals('COMPLETED', $lashing->status);
        $this->assertEquals($photoUrl, $lashing->photo_url);
        $this->assertNotNull($lashing->verified_at);
        $this->assertEquals($this->leadPic->id, $lashing->verified_by);
    }

    /**
     * Priority 4: getPackingListItemsForSession returns empty array when no real session units or documents exist.
     * Absolutely NO fake cargo fallback (SESSION-CARGO-).
     */
    public function test_packing_list_returns_empty_when_no_real_units_exist(): void
    {
        // Create a new session without any SessionUnits
        $emptySession = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->leadPic->id,
            'assignment_no'  => 'SES-NOPACK-' . Str::upper(Str::random(6)),
            'cargo_name'     => 'Empty Cargo Project',
            'total_quantity' => 200.00,
            'unit'           => 'TON',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $items = $this->movementService->getPackingListItemsForSession($emptySession);

        $this->assertIsArray($items);
        $this->assertEmpty($items, 'Must return empty array when no verified documents or session units exist');
    }

    /**
     * Priority 6: kondisi_barang accepts only exact enum values and rejects invalid strings with 422.
     */
    public function test_kondisi_barang_strict_validation(): void
    {
        $tongkang = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            ['barge_id' => $this->barge->id, 'allocated_quantity' => 500.00],
            $this->leadPic->id
        );

        $truck = $this->movementService->createMovement(
            $this->session,
            $this->step3,
            [
                'truck_id'           => $this->truck->id,
                'parent_movement_id' => $tongkang->id,
                'allocated_quantity' => 25.00,
            ],
            $this->leadPic->id
        );

        $validValues = ['LENGKAP_DAN_BAIK', 'RUSAK', 'KURANG', 'KEMASAN_SOBEK'];

        foreach ($validValues as $val) {
            $report = $this->movementService->saveMovementReportData(
                $this->session,
                $this->step4,
                $truck,
                [
                    'kondisi_barang' => $val,
                ],
                [],
                $this->leadPic->id,
                latitude: -1.26,
                longitude: 116.82,
                eventAt: Carbon::now()
            );

            $storedVal = $report->reportValues()->where('field_key', 'kondisi_barang')->first();
            $this->assertNotNull($storedVal);
            $this->assertEquals($val, $storedVal->value);
        }

        // Test invalid value
        $this->expectException(\App\Exceptions\BusinessException::class);
        $this->expectExceptionMessage("Nilai kondisi barang 'BAIK_LENGKAP' tidak valid");

        $this->movementService->saveMovementReportData(
            $this->session,
            $this->step4,
            $truck,
            [
                'kondisi_barang' => 'BAIK_LENGKAP',
            ],
            [],
            $this->leadPic->id,
            latitude: -1.26,
            longitude: 116.82,
            eventAt: Carbon::now()
        );
    }
}

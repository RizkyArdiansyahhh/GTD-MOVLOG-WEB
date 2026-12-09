<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WebOptimisticConcurrencyControlTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private Customer $customer;
    private Barge $barge;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private Movement $movement;
    private MovementService $movementService;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->movementService = app(MovementService::class);
        $checkpointService = app(SessionCheckpointService::class);

        $this->customer = Customer::create([
            'company_name' => 'PT OCC Web Test',
            'pic_name'     => 'Budi Web OCC',
            'email'        => 'budi@webocc.test',
            'phone'        => '081234567890',
        ]);

        $this->barge = Barge::create([
            'name'         => 'Tongkang OCC 01',
            'capacity_ton' => 3000.00,
            'call_sign'    => 'TO-01',
            'status'       => 'active',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-OCC-WEB-001',
            'cargo_name'     => 'Batu Bara',
            'total_quantity' => 3000,
            'unit'           => 'MT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->superAdmin->id,
        ]);

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->with('checkpoint')
            ->get()
            ->sortBy('checkpoint.sequence')
            ->values()
            ->first();

        $this->step1->update(['status' => SessionCheckpointStatus::IN_PROGRESS]);

        // Register movement for Step 1
        $this->movement = $this->movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id'      => $this->barge->id,
                'movement_name' => 'Tongkang OCC 01',
            ],
            $this->superAdmin->id
        );
    }

    /**
     * TEST 1: SesiPekerjaController::show provides movement report version in props for Web UI.
     */
    public function test_web_show_page_includes_report_version(): void
    {
        // First save establishes report at version = 2 (initial create in DB has version 1, first save increments to 2)
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Initial'],
            [],
            $this->superAdmin->id
        );

        $this->assertEquals(2, $report->version);

        $response = $this->actingAs($this->superAdmin)->get("/sesi-pekerja/{$this->session->id}");

        $response->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('KelolaSesi/Show')
                ->where('session.stages.0.movements.0.report.version', 2)
            );
    }

    /**
     * TEST 2: Web report save with valid base_version succeeds and increments version.
     */
    public function test_web_save_with_valid_base_version_succeeds_and_increments_version(): void
    {
        // Initial report save establishes version = 2
        $initialReport = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Version 1'],
            [],
            $this->superAdmin->id
        );
        $this->assertEquals(2, $initialReport->version);

        // Web saves with valid base_version = 2
        $response = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/reports", [
                'base_version' => 2,
                'fields'       => [
                    'nama_mv'       => 'MV Version 2 Web Update',
                    'nama_tongkang' => 'Tongkang OCC 01 Updated',
                ],
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Laporan armada berhasil disimpan.',
                'data'    => [
                    'id'      => $initialReport->id,
                    'version' => 3,
                ],
            ]);

        $initialReport->refresh();
        $this->assertEquals(3, $initialReport->version);

        $reportValue = ReportValue::where('report_id', $initialReport->id)
            ->where('field_key', 'nama_mv')
            ->first();
        $this->assertEquals('MV Version 2 Web Update', $reportValue->value);
    }

    /**
     * TEST 3: Web report save with stale base_version returns 409 VERSION_CONFLICT and does NOT overwrite DB.
     */
    public function test_web_save_with_stale_base_version_returns_409_and_preserves_data(): void
    {
        // Initial report: version = 2
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Base'],
            [],
            $this->superAdmin->id
        );
        $this->assertEquals(2, $report->version);

        // Simultaneous mobile update advances version from 2 to 3
        $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Updated By Mobile'],
            [],
            $this->superAdmin->id,
            baseVersion: 2
        );
        $report->refresh();
        $this->assertEquals(3, $report->version);

        // Web attempts to save with stale base_version = 2
        $response = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/reports", [
                'base_version' => 2,
                'fields'       => [
                    'nama_mv' => 'MV Overwrite Attempt Stale',
                ],
            ]);

        $response->assertStatus(409)
            ->assertJson([
                'error_code'     => 'VERSION_CONFLICT',
                'server_version' => 3,
            ]);

        // Verify database was NOT overwritten
        $report->refresh();
        $this->assertEquals(3, $report->version);
        $reportValue = ReportValue::where('report_id', $report->id)
            ->where('field_key', 'nama_mv')
            ->first();
        $this->assertEquals('MV Updated By Mobile', $reportValue->value);
    }

    /**
     * TEST 4: Web complete report with stale base_version returns 409 VERSION_CONFLICT.
     */
    public function test_web_complete_report_with_stale_base_version_returns_409(): void
    {
        // Initial report: version = 2
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            [
                'nama_mv'       => 'MV Complete Test',
                'nama_tongkang' => 'Tongkang OCC 01',
                'ciqp_status'   => 'CLEARED',
            ],
            [
                ['field_key' => 'foto_equipment_lct', 'photo_url' => 'https://s3/e.jpg'],
                ['field_key' => 'foto_ciqp_approval', 'photo_url' => 'https://s3/c.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/l.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/b.jpg'],
            ],
            $this->superAdmin->id
        );
        $this->assertEquals(2, $report->version);

        // An update increments version from 2 to 3
        $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Complete Test v2'],
            [],
            $this->superAdmin->id,
            baseVersion: 2
        );
        $report->refresh();
        $this->assertEquals(3, $report->version);

        // Web attempts to complete report using stale base_version = 2
        $response = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/complete-report", [
                'base_version' => 2,
            ]);

        $response->assertStatus(409)
            ->assertJson([
                'error_code'     => 'VERSION_CONFLICT',
                'server_version' => 3,
            ]);

        // Report must remain IN_PROGRESS
        $report->refresh();
        $this->assertEquals(ReportStatus::IN_PROGRESS, $report->status);
    }

    /**
     * TEST 5: Web complete report with valid base_version completes report and increments version.
     */
    public function test_web_complete_report_with_valid_base_version_succeeds(): void
    {
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            [
                'nama_mv'              => 'MV Complete Test',
                'nama_tongkang'         => 'Tongkang OCC 01',
                'kapasitas_tongkang'    => 5000,
                'sandar_longside'       => '2026-09-02 08:00:00',
                'status_bongkar'        => 'FINISHED',
                'jumlah_dipindah_sesi'  => 1000,
                'satuan'                => 'TON',
                'barge_cast_off'        => '2026-09-02 12:00:00',
            ],
            [
                ['field_key' => 'foto_sandar_longside', 'photo_url' => 'https://s3/sandar.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/lashing.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/b.jpg'],
            ],
            $this->superAdmin->id,
            latitude: -1.265386,
            longitude: 116.831200
        );
        $this->assertEquals(2, $report->version);

        $response = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/complete-report", [
                'base_version' => 2,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => "Laporan armada '{$this->movement->movement_name}' berhasil diselesaikan.",
                'data'    => [
                    'id'      => $report->id,
                    'version' => 3,
                    'status'  => ReportStatus::COMPLETED->value,
                ],
            ]);

        $report->refresh();
        $this->assertEquals(ReportStatus::COMPLETED, $report->status);
        $this->assertEquals(3, $report->version);
    }

    /**
     * TEST 6: Completed report is immutable: modifying returns 422 REPORT_ALREADY_COMPLETED, not 409.
     */
    public function test_modifying_completed_report_returns_422_not_409(): void
    {
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            [
                'nama_mv'              => 'MV Completed',
                'nama_tongkang'         => 'Tongkang OCC 01',
                'kapasitas_tongkang'    => 5000,
                'sandar_longside'       => '2026-09-02 08:00:00',
                'status_bongkar'        => 'FINISHED',
                'jumlah_dipindah_sesi'  => 1000,
                'satuan'                => 'TON',
                'barge_cast_off'        => '2026-09-02 12:00:00',
            ],
            [
                ['field_key' => 'foto_sandar_longside', 'photo_url' => 'https://s3/sandar.jpg'],
                ['field_key' => 'foto_lashing_tongkang', 'photo_url' => 'https://s3/lashing.jpg'],
                ['field_key' => 'foto_barge_cast_off', 'photo_url' => 'https://s3/b.jpg'],
            ],
            $this->superAdmin->id,
            latitude: -1.265386,
            longitude: 116.831200
        );
        $this->assertEquals(2, $report->version);

        $this->movementService->completeMovementReport($this->session, $this->step1, $this->movement, userId: (string) $this->superAdmin->id, baseVersion: 2);
        $report->refresh();
        $this->assertEquals(ReportStatus::COMPLETED, $report->status);
        $this->assertEquals(3, $report->version);

        // Attempt to save again even with correct base_version = 3
        $response = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/reports", [
                'base_version' => 3,
                'fields'       => [
                    'nama_mv' => 'MV Illegal Edit',
                ],
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'success'    => false,
                'error_code' => 'REPORT_ALREADY_COMPLETED',
            ]);
    }

    /**
     * TEST 7: Concurrent web edit simulation: First client wins (2->3), second client gets 409.
     */
    public function test_concurrent_web_edits_first_wins_second_conflicts(): void
    {
        $report = $this->movementService->saveMovementReportData(
            $this->session,
            $this->step1,
            $this->movement,
            ['nama_mv' => 'MV Concurrent Init'],
            [],
            $this->superAdmin->id
        );
        $this->assertEquals(2, $report->version);

        // Client A sends update with base_version = 2
        $responseA = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/reports", [
                'base_version' => 2,
                'fields'       => ['nama_mv' => 'MV Client A'],
            ]);
        $responseA->assertStatus(200);

        // Client B was loaded concurrently with base_version = 2 and sends update
        $responseB = $this->actingAs($this->superAdmin)
            ->postJson("/sesi-pekerja/{$this->session->id}/stages/{$this->step1->id}/movements/{$this->movement->id}/reports", [
                'base_version' => 2,
                'fields'       => ['nama_mv' => 'MV Client B Overwrite'],
            ]);
        $responseB->assertStatus(409)
            ->assertJson([
                'error_code'     => 'VERSION_CONFLICT',
                'server_version' => 3,
            ]);

        // DB state is from Client A, not Client B
        $report->refresh();
        $this->assertEquals(3, $report->version);
        $reportValue = ReportValue::where('report_id', $report->id)
            ->where('field_key', 'nama_mv')
            ->first();
        $this->assertEquals('MV Client A', $reportValue->value);
    }
}

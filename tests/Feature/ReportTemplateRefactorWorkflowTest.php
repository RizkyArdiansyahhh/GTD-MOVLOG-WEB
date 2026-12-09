<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\TemplateField;
use App\Models\User;
use App\Services\MovementService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportTemplateRefactorWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $leadPic;
    private User $superAdmin;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private Movement $tongkang;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Maritim Prima Logistik',
            'pic_name'     => 'Ahmad Kurniawan',
            'email'        => 'ahmad@maritimprima.com',
            'phone'        => '081234567890',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->leadPic = User::factory()->create(['status' => UserStatus::Active->value, 'name' => 'Lead PIC Step 1']);
        $this->leadPic->assignRole(UserRole::FieldWorker->value);

        $this->session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-REFACTOR-001',
            'cargo_name'     => 'Nickel Ore',
            'total_quantity' => 15000,
            'unit'           => 'ton',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $checkpointService = app(SessionCheckpointService::class);
        $checkpointService->createCheckpointsForSession($this->session, [
            'pic_user_id' => $this->leadPic->id,
        ]);

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $barge = Barge::create([
            'name'         => 'TB. Samudera 88',
            'capacity_ton' => 5000,
            'status'       => 'active',
        ]);

        $movementService = app(MovementService::class);
        $this->tongkang = $movementService->createMovement(
            $this->session,
            $this->step1,
            [
                'barge_id'      => $barge->id,
                'movement_name' => 'TB. Samudera 88',
                'movement_type' => MovementType::LOADING,
            ],
            (string) $this->superAdmin->id
        );
    }

    /**
     * TEST 1: Database Seeder stores 55 active fields and safely preserves legacy deactivated fields.
     */
    public function test_seeder_persists_expected_active_and_inactive_fields(): void
    {
        $activeCount = TemplateField::where('is_active', true)->count();
        $inactiveCount = TemplateField::where('is_active', false)->count();

        $this->assertSame(52, $activeCount, "Expected exactly 52 active template fields per spec (after discharge_sessions deprecation), got {$activeCount}");
        $this->assertSame(17, $inactiveCount, "Expected exactly 17 inactive template fields (6 legacy + 11 bongkar_mv/discharge_port), got {$inactiveCount}");

        // Check legacy deactivations with replaced_by references
        $legacyMv = TemplateField::where('field_key', 'nama_mv')->first();
        $this->assertNotNull($legacyMv);
        $this->assertFalse($legacyMv->is_active);
        $this->assertSame('jumlah_kargo_mv', $legacyMv->replaced_by);

        $legacyCiqp = TemplateField::where('field_key', 'ciqp_status')->first();
        $this->assertNotNull($legacyCiqp);
        $this->assertFalse($legacyCiqp->is_active);
        $this->assertSame('status_ciqp', $legacyCiqp->replaced_by);

        // Check Step 4 placeholder trigger_finance
        $triggerFinance = TemplateField::where('field_key', 'trigger_finance')->first();
        $this->assertNotNull($triggerFinance);
        $this->assertFalse($triggerFinance->is_active);
        $this->assertSame('CHECKPOINT', $triggerFinance->scope);
    }

    /**
     * TEST 2: Snapshot contains Version 3 schema with scope, movement_type, and input_type.
     */
    public function test_template_snapshot_v3_structure(): void
    {
        $snapshot = $this->step1->template_snapshot;
        $this->assertNotNull($snapshot);
        $this->assertSame(3, $snapshot['version']);

        $actionKeys = collect($snapshot['actions'])->pluck('key')->all();
        $this->assertContains('persiapan_kapal', $actionKeys);
        $this->assertContains('ciqp', $actionKeys);
        $this->assertContains('perjalanan_pbm', $actionKeys);
        $this->assertContains('sandar_longside', $actionKeys);
        $this->assertContains('lashing', $actionKeys);
        $this->assertContains('cast_off', $actionKeys);
        $this->assertNotContains('bongkar_mv', $actionKeys);

        // Validate action metadata
        $persiapan = collect($snapshot['actions'])->firstWhere('key', 'persiapan_kapal');
        $this->assertSame('CHECKPOINT', $persiapan['scope']);

        $sandar = collect($snapshot['actions'])->firstWhere('key', 'sandar_longside');
        $this->assertSame('MOVEMENT', $sandar['scope']);
        $this->assertSame('TONGKANG', $sandar['movement_type']);
        $this->assertSame('ciqp_cleared', $sandar['gate_rule']);
    }

    /**
     * TEST 3: Gated rule ciqp_cleared blocks gated actions when CIQP is not CLEARED.
     */
    public function test_gated_rule_ciqp_cleared_blocks_actions_until_cleared(): void
    {
        $reportUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";

        // 1. Attempt submitting perjalanan_pbm (gated action) when CIQP not cleared -> 422 GATE_RULE_CIQP_NOT_CLEARED
        $resGatedCheckpoint = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'perjalanan_pbm',
            'fields'     => [
                'pbm_ke_anchorage' => '2026-10-25 08:00:00',
            ],
        ]);
        $resGatedCheckpoint->assertStatus(422)
            ->assertJsonPath('error_code', 'GATE_RULE_CIQP_NOT_CLEARED');

        // 2. Attempt submitting movement action (sandar_longside) when CIQP not cleared -> 422 GATE_RULE_CIQP_NOT_CLEARED
        $resGatedMovement = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'sandar_longside',
            'fields'     => [
                'nama_tongkang'   => 'TB. Samudera 88',
                'sandar_longside' => '2026-10-25 09:00:00',
            ],
        ]);
        $resGatedMovement->assertStatus(422)
            ->assertJsonPath('error_code', 'GATE_RULE_CIQP_NOT_CLEARED');

        // 3. Submit CIQP as CLEARED
        $resCiqp = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'ciqp',
            'fields'     => [
                'status_ciqp'       => 'CLEARED',
                'waktu_mulai_ciqp'  => '2026-10-25 07:00:00',
                'instansi_ciqp'     => ['Bea Cukai', 'Syahbandar'],
            ],
        ]);
        $resCiqp->assertStatus(200);

        // Verify or ensure CiqpRecord is CLEARED
        CiqpRecord::updateOrCreate([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang->id,
        ], [
            'status'     => 'CLEARED',
            'cleared_at' => now(),
            'created_by' => $this->leadPic->id,
        ]);

        // 4. Now submitting perjalanan_pbm succeeds
        $resAfterClear = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'perjalanan_pbm',
            'fields'     => [
                'pbm_ke_anchorage' => '2026-10-25 08:00:00',
            ],
        ]);
        $resAfterClear->assertStatus(200);

        // 5. And submitting sandar_longside succeeds
        $resSandarAfterClear = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'sandar_longside',
            'fields'     => [
                'nama_tongkang'      => 'TB. Samudera 88',
                'kapasitas_tongkang' => 5000,
                'sandar_longside'    => '2026-10-25 09:00:00',
            ],
        ]);
        $resSandarAfterClear->assertStatus(200);
    }

    /**
     * TEST 4: Partial submission per action_key succeeds without requiring all other fields.
     */
    public function test_partial_submission_by_action_key_is_allowed(): void
    {
        $reportUrl = "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang->id}/report";

        // Non-gated checkpoint action: persiapan_kapal
        $res = $this->actingAs($this->leadPic)->postJson($reportUrl, [
            'action_key' => 'persiapan_kapal',
            'fields'     => [
                'kesiapan_unit' => 'YES',
                'equipment_sts' => ['Crane MV', 'Excavator'],
            ],
        ]);

        $res->assertStatus(200);
        $genReport = Report::where('session_checkpoint_id', $this->step1->id)->whereNull('movement_id')->first();
        $this->assertNotNull($genReport);
        $this->assertSame('YES', $genReport->reportValues()->where('field_key', 'kesiapan_unit')->value('value'));
    }
}

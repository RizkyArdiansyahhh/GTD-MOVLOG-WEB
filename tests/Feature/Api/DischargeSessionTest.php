<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\CiqpRecord;
use App\Models\Customer;
use App\Models\DischargeSession;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportTemplate;
use App\Models\ReportValue;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use Database\Seeders\ReportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DischargeSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $picA;
    private User $picB;
    private User $nonPic;
    private Customer $customer;
    private Barge $barge;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private Movement $tongkang1;
    private Movement $tongkang2;
    private PackingListItem $countItem;
    private PackingListItem $bulkItem;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('lms_db_testing', DB::connection()->getDatabaseName());

        foreach (['super-admin', 'supervisor', 'staff', 'field-worker'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super-admin');

        $this->picA = User::factory()->create();
        $this->picA->assignRole('field-worker');

        $this->picB = User::factory()->create();
        $this->picB->assignRole('field-worker');

        $this->nonPic = User::factory()->create();
        $this->nonPic->assignRole('field-worker');

        $this->customer = Customer::create([
            'company_name' => 'PT Test Logistik',
            'email'        => 'test@logistik.local',
            'phone'        => '08123456789',
            'address'      => 'Jakarta',
        ]);

        $this->barge = Barge::create([
            'name'         => 'BG Marine Test 01',
            'code'         => 'BG-TEST-01',
            'capacity'     => 100,
            'capacity_unit'=> 'TON',
            'status'       => 'active',
        ]);

        $this->seed(\Database\Seeders\CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();
        $cp2 = Checkpoint::where('sequence', 2)->firstOrFail();

        $tpl1 = ReportTemplate::where('checkpoint_id', $cp1->id)->first();
        $tpl2 = ReportTemplate::where('checkpoint_id', $cp2->id)->first();

        $this->session = ShippingSession::create([
            'assignment_no'  => 'ASN-DS-TEST-01',
            'customer_id'    => $this->customer->id,
            'origin'         => 'Anchorage',
            'destination'    => 'Port',
            'cargo_name'     => 'Alat Berat & Batubara',
            'total_quantity' => 100,
            'unit'           => 'TON',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
            'created_by'     => $this->superAdmin->id,
        ]);

        $this->step1 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $cp1->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
            'pic_user_id'         => $this->picA->id,
            'template_snapshot'   => $tpl1 ? [
                'template_id'            => $tpl1->id,
                'applies_to_report_type' => $tpl1->applies_to_report_type->value,
                'fields'                 => $tpl1->templateFields->toArray(),
                'photo_slots'            => $tpl1->templateFields->where('field_type', 'photo')->values()->toArray(),
            ] : [],
        ]);

        $this->step2 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $cp2->id,
            'status'              => SessionCheckpointStatus::PENDING,
            'pic_user_id'         => $this->picA->id,
            'template_snapshot'   => $tpl2 ? [
                'template_id'            => $tpl2->id,
                'applies_to_report_type' => $tpl2->applies_to_report_type->value,
                'fields'                 => $tpl2->templateFields->toArray(),
                'photo_slots'            => $tpl2->templateFields->where('field_type', 'photo')->values()->toArray(),
            ] : [],
        ]);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $this->picA->id,
            'is_primary'            => true,
            'responsibility_scope'  => 'ALL',
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step1->id,
            'user_id'               => $this->picB->id,
            'is_primary'            => false,
            'responsibility_scope'  => 'DISCHARGE_SESSION',
        ]);
        SessionCheckpointPic::create([
            'session_checkpoint_id' => $this->step2->id,
            'user_id'               => $this->picA->id,
            'is_primary'            => true,
            'responsibility_scope'  => 'ALL',
        ]);

        $this->tongkang1 = Movement::create([
            'session_checkpoint_id' => $this->step1->id,
            'barge_id'              => $this->barge->id,
            'movement_name'         => $this->barge->name,
            'movement_type'         => MovementType::TRANSFER,
            'allocated_quantity'    => 50,
            'allocated_unit'        => 'TON',
            'sequence'              => 1,
            'status'                => MovementStatus::IN_PROGRESS,
            'created_by'            => $this->superAdmin->id,
        ]);

        $this->tongkang2 = Movement::create([
            'session_checkpoint_id' => $this->step2->id,
            'barge_id'              => $this->barge->id,
            'movement_name'         => $this->barge->name,
            'movement_type'         => MovementType::TRANSFER,
            'allocated_quantity'    => 50,
            'allocated_unit'        => 'TON',
            'sequence'              => 1,
            'status'                => MovementStatus::IN_PROGRESS,
            'created_by'            => $this->superAdmin->id,
        ]);

        $this->countItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator PC300',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'total_quantity'      => 5,
            'unit'                => 'UNIT',
            'is_active'           => true,
        ]);

        $this->bulkItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 2,
            'item_name'           => 'Coal Bulk',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'total_quantity'      => 40,
            'unit'                => 'TON',
            'is_active'           => true,
        ]);
    }

    private function baseUrl(SessionCheckpoint $cp, Movement $mov): string
    {
        return "/api/v1/sessions/{$this->session->id}/checkpoints/{$cp->id}/movements/{$mov->id}/discharge-sessions";
    }

    public function test_session_numbering_is_stable_after_void_and_idempotent_void(): void
    {
        $url = $this->baseUrl($this->step1, $this->tongkang1);

        $r1 = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'items' => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 10.5]],
        ]);
        $r1->assertStatus(201);
        $this->assertSame(1, $r1->json('data.session_number'));
        $s1Id = $r1->json('data.id');

        $r2 = $this->actingAs($this->picB, 'sanctum')->postJson($url, [
            'items' => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 5.0]],
        ]);
        $r2->assertStatus(201);
        $this->assertSame(2, $r2->json('data.session_number'));

        // Void reason < 5 chars fails
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1Id}/void", [
            'base_version' => 1,
            'void_reason'  => 'abc',
        ])->assertStatus(422);

        // Void #1
        $void1 = $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1Id}/void", [
            'base_version' => 1,
            'void_reason'  => 'Salah input sesi pertama',
        ]);
        $void1->assertStatus(200);
        $this->assertTrue($void1->json('data.is_voided'));

        // Void again -> idempotent 200 OK
        $void2 = $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1Id}/void", [
            'base_version' => 1,
            'void_reason'  => 'Salah input sesi pertama',
        ]);
        $void2->assertStatus(200);
        $this->assertTrue($void2->json('data.is_voided'));

        // New session gets #3 (never #1 or #2)
        $r3 = $this->actingAs($this->picA, 'sanctum')->postJson($url, []);
        $r3->assertStatus(201);
        $this->assertSame(3, $r3->json('data.session_number'));
    }

    public function test_concurrent_pics_do_not_mutate_report_version_and_per_session_occ_works(): void
    {
        $url = $this->baseUrl($this->step1, $this->tongkang1);

        // Auto-creates report in DRAFT with version=1
        $r1 = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'items' => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 10]],
        ]);
        $r1->assertStatus(201);
        $s1Id = $r1->json('data.id');

        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $this->tongkang1->id)
            ->firstOrFail();
        $this->assertSame(ReportStatus::DRAFT, $report->status);
        $this->assertSame(1, (int) $report->version);

        // PIC B opens #2 simultaneously -> report.version remains 1
        $r2 = $this->actingAs($this->picB, 'sanctum')->postJson($url, [
            'items' => [['packing_list_item_id' => $this->countItem->id, 'quantity' => 2]],
        ]);
        $r2->assertStatus(201);
        $this->assertSame(1, (int) $report->fresh()->version);

        // PIC B updates session #1 (version 1 -> 2)
        $upd = $this->actingAs($this->picB, 'sanctum')->patchJson("{$url}/{$s1Id}/items", [
            'base_version' => 1,
            'add_items'    => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 4]],
        ]);
        $upd->assertStatus(200);
        $this->assertSame(2, $upd->json('data.version'));
        $this->assertSame(1, (int) $report->fresh()->version);

        // PIC A sends stale base_version=1 -> 409 VERSION_CONFLICT
        $stale = $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1Id}/close", [
            'base_version' => 1,
        ]);
        $stale->assertStatus(409);
        $this->assertSame('VERSION_CONFLICT', $stale->json('error_code'));
    }

    public function test_multi_item_count_bulk_and_immutable_edit_history(): void
    {
        $url = $this->baseUrl($this->step1, $this->tongkang1);

        // Decimal on COUNT item rejected
        $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'items' => [['packing_list_item_id' => $this->countItem->id, 'quantity' => 1.5]],
        ])->assertStatus(422);

        // Create multi-item session (COUNT + BULK)
        $res = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'items' => [
                ['packing_list_item_id' => $this->countItem->id, 'quantity' => 2],
                ['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 12.75],
            ],
        ]);
        $res->assertStatus(201);
        $sId = $res->json('data.id');
        $bulkLogId = collect($res->json('data.items'))->firstWhere('packing_list_item_id', $this->bulkItem->id)['id'];

        // Edit bulk item via replace_items -> old row voided with reason 'diubah' and replaced_by_log_id
        $edit = $this->actingAs($this->picA, 'sanctum')->patchJson("{$url}/{$sId}/items", [
            'base_version'  => 1,
            'replace_items' => [
                ['log_id' => $bulkLogId, 'quantity' => 15.25],
            ],
        ]);
        $edit->assertStatus(200);

        $oldLog = QuantityLog::findOrFail($bulkLogId);
        $this->assertNotNull($oldLog->voided_at);
        $this->assertSame('diubah', $oldLog->void_reason);
        $this->assertNotNull($oldLog->replaced_by_log_id);
        $this->assertSame(17.25, (float) $edit->json('data.total_quantity'));
    }

    public function test_non_blocking_warnings_and_no_double_count_and_legacy_wrapper(): void
    {
        $url1 = $this->baseUrl($this->step1, $this->tongkang1);
        $url2 = $this->baseUrl($this->step2, $this->tongkang1);

        // Step 1: log 10 TON on bulkItem (leaving 30 TON), then on Step 2 log 55 TON (exceeds remaining 40, allocated 50, previous step 10)
        // Also log countItem (UNIT) on tongkang2 (allocated_unit TON) -> unit_mismatch
        $r1 = $this->actingAs($this->picA, 'sanctum')->postJson($url1, [
            'items' => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 10]],
        ]);
        $r1->assertStatus(201);

        $r2 = $this->actingAs($this->picA, 'sanctum')->postJson($url2, [
            'items' => [
                ['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 55],
                ['packing_list_item_id' => $this->countItem->id, 'quantity' => 1],
            ],
        ]);
        $r2->assertStatus(201);
        $warnCodes = collect($r2->json('warnings'))->pluck('code')->all();
        $this->assertContains('exceeds_remaining', $warnCodes);
        $this->assertContains('exceeds_allocated_quantity', $warnCodes);
        $this->assertContains('exceeds_previous_step', $warnCodes);
        $this->assertContains('unit_mismatch', $warnCodes);

        // Close without photo emits session_without_photo
        $close = $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/{$r1->json('data.id')}/close", [
            'base_version' => 1,
        ]);
        $close->assertStatus(200);
        $this->assertContains('session_without_photo', collect($close->json('warnings'))->pluck('code')->all());

        // No double count when legacy report fields are submitted via /report
        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);
        $beforeCount = QuantityLog::where('movement_id', $this->tongkang1->id)->count();
        $lashingRes = $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            [
                'fields' => [
                    'status_lashing' => 'DONE',
                ],
            ]
        );
        $lashingRes->assertStatus(200);
        $this->assertSame($beforeCount, QuantityLog::where('movement_id', $this->tongkang1->id)->count());
        $this->assertContains('bongkar_not_finished', collect($lashingRes->json('warnings'))->pluck('code')->all());

        // Legacy /discharge-progress wraps into a CLOSED legacy_api session
        $legacyRes = $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/discharge-progress",
            [
                'quantity'             => 5,
                'packing_list_item_id' => $this->bulkItem->id,
                'notes'                => 'Legacy client entry',
            ]
        );
        $legacyRes->assertStatus(201);
        $legacySession = DischargeSession::where('movement_id', $this->tongkang1->id)
            ->where('source', DischargeSession::SOURCE_LEGACY_API)
            ->first();
        $this->assertNotNull($legacySession);
        $this->assertSame(DischargeSession::STATUS_CLOSED, $legacySession->status);
    }

    public function test_finish_reopen_late_photo_permissions_and_legacy_data_and_no_packing_list(): void
    {
        Storage::fake('public');

        // Non-PIC rejected 403
        $url1 = $this->baseUrl($this->step1, $this->tongkang1);
        $this->actingAs($this->nonPic, 'sanctum')->postJson($url1, [])->assertStatus(403);

        // Session without packing list item
        $r1 = $this->actingAs($this->picA, 'sanctum')->postJson($url1, [
            'items' => [['quantity' => 7.5, 'unit' => 'TON', 'notes' => 'Tanpa packing list']],
        ]);
        $r1->assertStatus(201);
        $s1Id = $r1->json('data.id');

        // Cannot finish bongkar while OPEN session exists
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/finish-bongkar")
            ->assertStatus(422);

        // Close session
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/{$s1Id}/close", [
            'base_version' => 1,
        ])->assertStatus(200);

        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);

        // Late photo upload on CLOSED session before report COMPLETED
        $photoRes = $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/photos",
            [
                'field_key'            => 'foto_progress_bongkar',
                'discharge_session_id' => $s1Id,
                'photo'                => UploadedFile::fake()->image('late.jpg'),
            ]
        );
        $photoRes->assertStatus(201);
        $this->assertTrue($photoRes->json('data.late_upload'));

        // Finish bongkar succeeds
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/finish-bongkar")
            ->assertStatus(200)
            ->assertJsonPath('data.bongkar_status', 'FINISHED');

        // Reopen bongkar requires >= 5 chars
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/reopen-bongkar", [
            'reopen_reason' => 'no',
        ])->assertStatus(422);

        // Simulate report COMPLETED -> only Super Admin can void or reopen
        $report = Report::where('session_checkpoint_id', $this->step1->id)
            ->where('movement_id', $this->tongkang1->id)
            ->firstOrFail();
        $report->update(['status' => ReportStatus::COMPLETED]);

        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/{$s1Id}/void", [
            'base_version' => 2,
            'void_reason'  => 'Coba void setelah completed',
        ])->assertStatus(403);

        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/reopen-bongkar", [
            'reopen_reason' => 'Coba reopen setelah completed',
        ])->assertStatus(403);

        // Late photo upload rejected after report COMPLETED
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/photos",
            [
                'field_key'            => 'foto_progress_bongkar',
                'discharge_session_id' => $s1Id,
                'photo'                => UploadedFile::fake()->image('too_late.jpg'),
            ]
        )->assertStatus(422);

        // SuperAdmin can reopen
        $this->actingAs($this->superAdmin, 'sanctum')->postJson("{$url1}/reopen-bongkar", [
            'reopen_reason' => 'Revisi oleh Super Admin',
        ])->assertStatus(200);

        // Legacy unlinked QuantityLog & ReportPhoto appear in legacy_notes ("Catatan Sebelumnya (Legacy)")
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'report_id'             => $report->id,
            'discharge_session_id'  => null,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 3.0,
            'unit'                  => 'TON',
            'client_event_id'       => 'legacy-backfill-001',
            'reported_by'           => $this->picA->id,
            'reported_at'           => now(),
        ]);
        ReportPhoto::create([
            'report_id'            => $report->id,
            'discharge_session_id' => null,
            'field_key'            => 'foto_progress_bongkar',
            'photo_url'            => '/storage/reports/photos/legacy.jpg',
        ]);

        $listRes = $this->actingAs($this->picA, 'sanctum')->getJson($url1);
        $listRes->assertStatus(200);
        $this->assertSame('Catatan Sebelumnya (Legacy)', $listRes->json('data.legacy_notes.label'));
        $this->assertCount(1, $listRes->json('data.legacy_notes.items'));
        $this->assertCount(1, $listRes->json('data.legacy_notes.photos'));

        // Phase 2 Web MonitoringCheckpointController prop check
        $webRes = $this->actingAs($this->superAdmin)->get("/monitoring-checkpoint/{$this->session->assignment_no}");
        $webRes->assertStatus(200);
        $webRes->assertInertia(fn ($page) => $page
            ->component('MonitoringCheckpoint/CheckpointDetail')
            ->has('shipment.steps.0.movements.0.dischargeSessions.sessions', 1)
            ->where('shipment.steps.0.movements.0.dischargeSessions.legacy_notes.label', 'Catatan Sebelumnya (Legacy)')
        );
    }

    public function test_legacy_client_status_bongkar_finished_and_lms_db_completed_session_do_not_regress(): void
    {
        // (a) Legacy client logs via /discharge-progress then sets status_bongkar=FINISHED via /report
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/discharge-progress",
            [
                'quantity'             => 10,
                'packing_list_item_id' => $this->bulkItem->id,
                'notes'                => 'Legacy progress',
            ]
        )->assertStatus(201);

        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);

        // Option (b): legacy status_bongkar via /report is rejected with 422 LEGACY_DISCHARGE_FIELDS_DISABLED
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            [
                'fields' => [
                    'status_bongkar' => 'FINISHED',
                ],
            ]
        )->assertStatus(422)
            ->assertJsonPath('error_code', 'LEGACY_DISCHARGE_FIELDS_DISABLED')
            ->assertJsonPath('message', 'Gunakan Sesi Bongkar; perbarui aplikasi');

        // Legacy /discharge-progress still wraps into a CLOSED legacy_api session
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/discharge-progress",
            [
                'quantity' => 5,
                'unit' => 'UNIT',
            ]
        )->assertStatus(201);

        // (b) Simulate lms_db completed movement/report (ReportStatus::COMPLETED, no discharge_sessions, legacy quantity_log)
        $report2 = Report::create([
            'session_checkpoint_id' => $this->step2->id,
            'movement_id'           => $this->tongkang1->id,
            'report_template_id'    => ReportTemplate::where('checkpoint_id', $this->step2->checkpoint_id)->value('id'),
            'report_type'           => \App\Enums\ReportType::Movement,
            'scope'                 => 'MOVEMENT',
            'status'                => ReportStatus::COMPLETED,
            'moved_quantity'        => 10,
            'version'               => 2,
            'created_by'            => $this->picA->id,
            'sync_status'           => \App\Enums\SyncStatus::SYNCED,
        ]);
        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step2->id,
            'movement_id'           => $this->tongkang1->id,
            'report_id'             => $report2->id,
            'discharge_session_id'  => null,
            'action_key'            => 'discharge_port',
            'quantity'              => 10,
            'unit'                  => 'TON',
            'client_event_id'       => 'lms-db-legacy-completed-001',
            'reported_by'           => $this->picA->id,
            'reported_at'           => now(),
        ]);

        $step2List = $this->actingAs($this->picA, 'sanctum')->getJson($this->baseUrl($this->step2, $this->tongkang1));
        $step2List->assertStatus(200);
        $this->assertSame('FINISHED', $step2List->json('data.bongkar_status'));
        $this->assertSame(ReportStatus::COMPLETED, $report2->fresh()->status);
    }

    public function test_audit_1c_legacy_form_does_not_write_quantity_logs_when_disabled(): void
    {
        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);

        $res = $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            [
                'fields' => [
                    'jumlah_dipindah_sesi' => '15',
                    'packing_list_item'    => $this->bulkItem->id,
                ],
            ]
        );
        $res->assertStatus(422)
            ->assertJsonPath('error_code', 'LEGACY_DISCHARGE_FIELDS_DISABLED')
            ->assertJsonPath('message', 'Gunakan Sesi Bongkar; perbarui aplikasi');

        $this->assertSame(
            0,
            QuantityLog::where('movement_id', $this->tongkang1->id)->count(),
            'Form lama via /report ditolak 422 dan tidak menulis quantity_logs.'
        );
    }

    public function test_new_session_snapshot_contains_exact_expected_action_keys_per_step_and_anti_regression(): void
    {
        $this->seed(\Database\Seeders\CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $newSession = ShippingSession::create([
            'assignment_no'  => 'ASN-CONTRACT-01',
            'customer_id'    => $this->customer->id,
            'origin'         => 'Anchorage',
            'destination'    => 'Site',
            'cargo_name'     => 'Excavator',
            'total_quantity' => 10,
            'unit'           => 'UNIT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
            'created_by'     => $this->superAdmin->id,
        ]);

        app(\App\Services\SessionCheckpointService::class)->createCheckpointsForSession($newSession);

        $bySeq = SessionCheckpoint::where('shipping_session_id', $newSession->id)
            ->with('checkpoint')
            ->get()
            ->keyBy(fn ($sc) => (int) $sc->checkpoint->sequence);

        $sessionModeConfig = config('packing_list.session_mode_actions', []);

        foreach ([1, 2, 3, 4] as $seq) {
            $snapshot = $bySeq[$seq]->template_snapshot;
            $actualKeys = collect($snapshot['actions'] ?? [])->pluck('key')->values()->all();

            // Anti-regression: derive expected actions dynamically from master template (active) + config session_mode_actions
            $masterTemplate = ReportTemplate::where('checkpoint_id', $bySeq[$seq]->checkpoint_id)
                ->with('templateFields')
                ->firstOrFail();
            $masterActiveActionKeys = $masterTemplate->templateFields
                ->where('is_active', true)
                ->pluck('action_key')
                ->filter()
                ->unique()
                ->values()
                ->all();
            $configuredSessionKeys = array_keys($sessionModeConfig[$seq] ?? []);
            $requiredActionKeys = array_values(array_unique(array_merge($masterActiveActionKeys, $configuredSessionKeys)));

            foreach ($requiredActionKeys as $reqKey) {
                $this->assertContains(
                    $reqKey,
                    $actualKeys,
                    "Anti-regression: action '{$reqKey}' (Step {$seq}) hilang dari template_snapshot['actions']."
                );
            }
        }

        // Verify session-mode action shape on Step 1 & Step 2
        $bongkarMv = collect($bySeq[1]->template_snapshot['actions'])->firstWhere('key', 'bongkar_mv');
        $this->assertSame('discharge_sessions', $bongkarMv['mode'] ?? null);
        $this->assertSame('MOVEMENT', $bongkarMv['scope'] ?? null);
        $this->assertSame([], $bongkarMv['fields'] ?? null);
        $this->assertSame([], $bongkarMv['photo_slots'] ?? null);

        $dischargePort = collect($bySeq[2]->template_snapshot['actions'])->firstWhere('key', 'discharge_port');
        $this->assertSame('discharge_sessions', $dischargePort['mode'] ?? null);
        $this->assertSame('MOVEMENT', $dischargePort['scope'] ?? null);
        $this->assertSame([], $dischargePort['fields'] ?? null);
        $this->assertSame([], $dischargePort['photo_slots'] ?? null);
    }

    public function test_backfill_snapshots_command_dry_run_and_idempotency(): void
    {
        // Step 1 is IN_PROGRESS without bongkar_mv in actions and with active old field in snapshot
        $this->step1->update([
            'status'            => SessionCheckpointStatus::IN_PROGRESS,
            'template_snapshot' => [
                'actions' => [
                    ['key' => 'sandar_longside', 'title' => 'Sandar Longside', 'scope' => 'MOVEMENT'],
                ],
                'fields' => [
                    ['field_key' => 'jumlah_dipindah_sesi', 'is_active' => true, 'required' => true],
                ],
                'photo_slots' => [
                    ['field_key' => 'foto_progress_bongkar', 'is_active' => true, 'required' => false],
                ],
            ],
        ]);
        // Step 2 is COMPLETED -> MUST NOT be touched
        $originalStep2Snap = ['actions' => [['key' => 'berthing', 'title' => 'Berthing']]];
        $this->step2->update([
            'status'            => SessionCheckpointStatus::COMPLETED,
            'template_snapshot' => $originalStep2Snap,
        ]);

        // Dry-run does not modify DB
        $this->artisan('discharge-sessions:backfill-snapshots --dry-run')->assertExitCode(0);
        $this->assertNull(collect($this->step1->fresh()->template_snapshot['actions'])->firstWhere('key', 'bongkar_mv'));

        // Actual run updates Step 1 and skips COMPLETED Step 2
        $this->artisan('discharge-sessions:backfill-snapshots')->assertExitCode(0);
        $step1Snap = $this->step1->fresh()->template_snapshot;
        $bongkarAction = collect($step1Snap['actions'])->firstWhere('key', 'bongkar_mv');
        $this->assertNotNull($bongkarAction);
        $this->assertSame('discharge_sessions', $bongkarAction['mode']);
        $this->assertFalse($step1Snap['fields'][0]['is_active']);
        $this->assertSame('discharge_sessions', $step1Snap['fields'][0]['replaced_by']);
        $this->assertFalse($step1Snap['photo_slots'][0]['is_active']);
        $this->assertSame($originalStep2Snap, $this->step2->fresh()->template_snapshot);

        // Second run is idempotent
        $this->artisan('discharge-sessions:backfill-snapshots')->assertExitCode(0);
        $this->assertSame($step1Snap, $this->step1->fresh()->template_snapshot);
    }

    public function test_session_mode_action_validation_and_derived_status_in_report_resource(): void
    {
        $url1 = $this->baseUrl($this->step1, $this->tongkang1);

        // Before any session: report resource shows NOT_STARTED
        $s1 = $this->actingAs($this->picA, 'sanctum')->postJson($url1, [
            'items' => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 5]],
        ])->assertStatus(201);
        $s1Id = $s1->json('data.id');

        $reportRes1 = $this->actingAs($this->picA, 'sanctum')->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report"
        )->assertStatus(200);
        $this->assertSame('IN_PROGRESS', $reportRes1->json('data.bongkar_status'));
        $this->assertSame(1, $reportRes1->json('data.discharge_sessions_count'));

        // Close + Finish Bongkar -> FINISHED
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/{$s1Id}/close", ['base_version' => 1])->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/finish-bongkar")->assertStatus(200);

        $reportRes2 = $this->actingAs($this->picA, 'sanctum')->getJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report"
        )->assertStatus(200);
        $this->assertSame('FINISHED', $reportRes2->json('data.bongkar_status'));
        $this->assertSame(1, $reportRes2->json('data.discharge_sessions_count'));
    }

    public function test_report_rejects_422_for_every_disabled_legacy_discharge_field(): void
    {
        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);

        $disabledFields = [
            'jumlah_dipindah_sesi'   => '10',
            'jumlah_didischarge_sesi' => '10',
            'packing_list_item'      => $this->bulkItem->id,
            'status_bongkar'         => 'FINISHED',
            'status_proses_bongkar'  => 'FINISHED',
            'status_discharge'       => 'FINISHED',
            'total_dipindah'         => '10',
            'foto_progress_bongkar'  => 'https://s3/old.jpg',
            'foto_discharge_port'    => 'https://s3/old-port.jpg',
        ];

        foreach ($disabledFields as $fieldKey => $value) {
            $res = $this->actingAs($this->picA, 'sanctum')->postJson(
                "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
                [
                    'fields' => [$fieldKey => $value],
                ]
            );
            $res->assertStatus(422)
                ->assertJsonPath('error_code', 'LEGACY_DISCHARGE_FIELDS_DISABLED')
                ->assertJsonPath('message', 'Gunakan Sesi Bongkar; perbarui aplikasi');
        }

        $this->assertSame(0, QuantityLog::where('movement_id', $this->tongkang1->id)->count());
    }

    public function test_complete_checkpoint_blocked_422_when_active_packing_list_incomplete_and_succeeds_at_100_percent(): void
    {
        config(['packing_list.completion_gate_enabled' => true]);

        // Keep only countItem (total_quantity = 10) active for deterministic 100% check
        $this->countItem->update(['total_quantity' => 10]);
        $this->bulkItem->update(['is_active' => false]);

        // Clear CIQP + satisfy general report & movement report requirements on Step 1
        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);
        \App\Models\Lashing::create([
            'movement_id'         => $this->tongkang1->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
        ]);
        $this->step1->update([
            'template_snapshot' => [
                'fields'      => [],
                'photo_slots' => [],
                'actions'     => [],
            ],
        ]);

        // Tongkang 1 unloads only 4 of 10 -> finish bongkar allowed (multi-barge), report completed
        $url1 = $this->baseUrl($this->step1, $this->tongkang1);
        $s1 = $this->actingAs($this->picA, 'sanctum')->postJson($url1, [
            'client_event_id' => 'pl-gate-s1',
            'items'           => [
                ['packing_list_item_id' => $this->countItem->id, 'quantity' => 4, 'unit' => 'UNIT'],
            ],
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/{$s1}/close", ['base_version' => 1])->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url1}/finish-bongkar")->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            ['latitude' => -1.25, 'longitude' => 116.83, 'event_at' => now()->toIso8601String()]
        )->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/complete"
        )->assertStatus(200);

        // Complete Checkpoint MUST BE BLOCKED 422 PACKING_LIST_INCOMPLETE (4 / 10)
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete"
        )->assertStatus(422)
            ->assertJsonPath('error_code', 'PACKING_LIST_INCOMPLETE');

        // Tongkang 2 unloads remaining 6 of 10 -> total 10/10 (100%) -> Complete Checkpoint SUCCEEDS
        $tongkang2 = Movement::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_type'         => MovementType::TRANSFER,
            'movement_name'         => 'BG Gate 02',
            'allocated_quantity'    => 10,
            'allocated_unit'        => 'UNIT',
            'status'                => MovementStatus::IN_PROGRESS,
            'created_by'            => $this->picA->id,
        ]);
        \App\Models\Lashing::create([
            'movement_id'         => $tongkang2->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
        ]);
        $url2 = $this->baseUrl($this->step1, $tongkang2);
        $s2 = $this->actingAs($this->picA, 'sanctum')->postJson($url2, [
            'client_event_id' => 'pl-gate-s2',
            'items'           => [
                ['packing_list_item_id' => $this->countItem->id, 'quantity' => 6, 'unit' => 'UNIT'],
            ],
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url2}/{$s2}/close", ['base_version' => 1])->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url2}/finish-bongkar")->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang2->id}/report",
            ['latitude' => -1.25, 'longitude' => 116.83, 'event_at' => now()->toIso8601String()]
        )->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$tongkang2->id}/report/complete"
        )->assertStatus(200);

        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete"
        )->assertStatus(200);
    }

    public function test_bongkar_exceeding_packing_list_returns_201_with_warning_not_422(): void
    {
        $bulkItem = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 10,
            'item_name'           => 'Batu Bara Toleransi',
            'total_quantity'      => 100.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $url = $this->baseUrl($this->step1, $this->tongkang1);

        // Bongkar 100.4 MT dari total 100 MT -> harus 201 dengan warning exceeds_remaining, BUKAN 422
        $resp = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'client_event_id' => 'over-100-4-mt',
            'items'           => [
                ['packing_list_item_id' => $bulkItem->id, 'quantity' => 100.4, 'unit' => 'MT'],
            ],
        ]);

        $resp->assertStatus(201);
        $warningCodes = collect($resp->json('warnings'))->pluck('code')->all();
        $this->assertContains('exceeds_remaining', $warningCodes);
    }

    public function test_completion_gate_default_disabled_allows_completing_below_100_percent(): void
    {
        $this->assertFalse((bool) config('packing_list.completion_gate_enabled'));

        $this->countItem->update(['total_quantity' => 10]);
        $this->bulkItem->update(['is_active' => false]);

        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);
        \App\Models\Lashing::create([
            'movement_id'         => $this->tongkang1->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
        ]);
        $this->step1->update([
            'template_snapshot' => ['fields' => [], 'photo_slots' => [], 'actions' => []],
        ]);

        // Unload only 4 of 10 (40%) -> gate disabled (default false) must allow 200 OK
        $url = $this->baseUrl($this->step1, $this->tongkang1);
        $s1 = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'client_event_id' => 'gate-off-s1',
            'items'           => [['packing_list_item_id' => $this->countItem->id, 'quantity' => 4, 'unit' => 'UNIT']],
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1}/close", ['base_version' => 1])->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/finish-bongkar")->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            ['latitude' => -1.25, 'longitude' => 116.83, 'event_at' => now()->toIso8601String()]
        )->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/complete"
        )->assertStatus(200);

        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete"
        )->assertStatus(200);
    }

    public function test_completion_gate_enabled_respects_tolerance_and_allows_supervisor_force_complete_with_reason(): void
    {
        config(['packing_list.completion_gate_enabled' => true]);
        config(['packing_list.quantity_tolerance_percent' => 0.5]);

        $this->countItem->update(['is_active' => false]);
        $this->bulkItem->update(['total_quantity' => 100.0, 'is_active' => true]);

        CiqpRecord::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'status'                => 'CLEARED',
        ]);
        \App\Models\Lashing::create([
            'movement_id'         => $this->tongkang1->id,
            'checkpoint_sequence' => 1,
            'status'              => 'DONE',
        ]);
        $this->step1->update([
            'template_snapshot' => ['fields' => [], 'photo_slots' => [], 'actions' => []],
        ]);

        // Unload 99.0 MT out of 100 MT (below 99.5% tolerance)
        $url = $this->baseUrl($this->step1, $this->tongkang1);
        $s1 = $this->actingAs($this->picA, 'sanctum')->postJson($url, [
            'client_event_id' => 'gate-on-below-tol',
            'items'           => [['packing_list_item_id' => $this->bulkItem->id, 'quantity' => 99.0, 'unit' => 'MT']],
        ])->assertStatus(201)->json('data.id');
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/{$s1}/close", ['base_version' => 1])->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson("{$url}/finish-bongkar")->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report",
            ['latitude' => -1.25, 'longitude' => 116.83, 'event_at' => now()->toIso8601String()]
        )->assertStatus(200);
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/movements/{$this->tongkang1->id}/report/complete"
        )->assertStatus(200);

        // 1. Normal complete blocked 422 PACKING_LIST_INCOMPLETE
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete"
        )->assertStatus(422)
            ->assertJsonPath('error_code', 'PACKING_LIST_INCOMPLETE');

        // 2. Field-worker cannot force_complete -> 403
        $this->actingAs($this->picA, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete",
            ['force_complete' => true, 'reason' => 'Susut muatan']
        )->assertStatus(403);

        // 3. Supervisor force_complete without reason -> 422 FORCE_COMPLETE_REASON_REQUIRED
        $supervisor = User::factory()->create();
        $supervisor->assignRole('supervisor');

        $this->actingAs($supervisor, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete",
            ['force_complete' => true, 'reason' => '   ']
        )->assertStatus(422)
            ->assertJsonPath('error_code', 'FORCE_COMPLETE_REASON_REQUIRED');

        // 4. Supervisor force_complete WITH reason -> 200 OK & logged in activity_log
        $this->actingAs($supervisor, 'sanctum')->postJson(
            "/api/v1/sessions/{$this->session->id}/checkpoints/{$this->step1->id}/complete",
            ['force_complete' => true, 'reason' => 'Susut timbang 1 MT disetujui supervisor']
        )->assertStatus(200);

        $this->assertDatabaseHas('activity_log', [
            'log_name'     => 'checkpoint',
            'event'        => 'force_completed',
            'subject_id'   => (string) $this->step1->id,
            'causer_id'    => (string) $supervisor->id,
        ]);
    }
}

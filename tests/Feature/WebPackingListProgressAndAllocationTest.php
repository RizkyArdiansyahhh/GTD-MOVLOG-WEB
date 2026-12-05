<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class WebPackingListProgressAndAllocationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $supervisor;
    private User $staff;
    private User $fieldWorker;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private SessionCheckpoint $step3;
    private SessionCheckpoint $step4;
    private PackingListItem $item;
    private Movement $barge;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'supervisor', 'staff', 'field-worker'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        $this->superAdmin = User::factory()->create();
        $this->superAdmin->assignRole('super-admin');

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('supervisor');

        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');

        $this->fieldWorker = User::factory()->create();
        $this->fieldWorker->assignRole('field-worker');

        $customer = Customer::create([
            'company_name' => 'PT Tambang Nusantara',
            'email'        => 'ops@tambang.test',
        ]);

        $checkpoints = [];
        foreach ([
            1 => 'Kapal',
            2 => 'Tongkang',
            3 => 'Pelabuhan',
            4 => 'Site',
        ] as $seq => $name) {
            $checkpoints[$seq] = Checkpoint::firstOrCreate(
                ['sequence' => $seq],
                ['name' => $name, 'description' => "Tahap {$seq}"]
            );
        }

        $this->session = ShippingSession::create([
            'customer_id'           => $customer->id,
            'created_by'            => $this->superAdmin->id,
            'assignment_no'         => 'WEB-PL-2026-001',
            'cargo_name'            => 'Batu Bara Thermal',
            'total_quantity'        => 1000.0,
            'unit'                  => 'MT',
            'cargo_type'            => PackingListItem::MEASURE_BULK,
            'requires_lashing'      => true,
            'status'                => ShippingSessionStatus::IN_TRANSIT,
            'current_checkpoint_id' => $checkpoints[1]->id,
        ]);

        $this->step1 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $checkpoints[1]->id,
            'pic_user_id'         => $this->fieldWorker->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);
        $this->step2 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $checkpoints[2]->id,
            'pic_user_id'         => $this->fieldWorker->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        $this->step3 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $checkpoints[3]->id,
            'pic_user_id'         => $this->fieldWorker->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);
        $this->step4 = SessionCheckpoint::create([
            'shipping_session_id' => $this->session->id,
            'checkpoint_id'       => $checkpoints[4]->id,
            'pic_user_id'         => $this->fieldWorker->id,
            'status'              => SessionCheckpointStatus::PENDING,
        ]);

        $this->item = PackingListItem::create([
            'shipping_session_id' => $this->session->id,
            'line_no'             => 1,
            'item_name'           => 'Batu Bara Thermal GAR 4200',
            'total_quantity'      => 1000.0,
            'unit'                => 'MT',
            'measure_type'        => PackingListItem::MEASURE_BULK,
            'is_active'           => true,
        ]);

        $this->barge = Movement::create([
            'session_checkpoint_id' => $this->step1->id,
            'created_by'            => $this->fieldWorker->id,
            'movement_name'         => 'BG Mahakam 01',
            'movement_type'         => MovementType::TRANSFER,
            'sequence'              => 1,
            'status'                => MovementStatus::IN_PROGRESS,
            'allocated_quantity'    => 500.0,
            'allocated_unit'        => 'MT',
        ]);

        $template = ReportTemplate::create([
            'checkpoint_id'          => $checkpoints[1]->id,
            'name'                   => 'Template Tahap 1 Test',
            'applies_to_report_type' => \App\Enums\ReportType::cases()[0]->value,
        ]);

        $report = Report::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->barge->id,
            'report_template_id'    => $template->id,
            'report_type'           => \App\Enums\ReportType::cases()[0]->value,
            'created_by'            => $this->fieldWorker->id,
            'status'                => 'in_progress',
            'event_at'              => now(),
        ]);

        QuantityLog::create([
            'shipping_session_id'   => $this->session->id,
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->barge->id,
            'packing_list_item_id'  => $this->item->id,
            'report_id'             => $report->id,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 400.0,
            'unit'                  => 'MT',
            'client_event_id'       => 'web-test-' . Str::ulid(),
            'reported_by'           => $this->fieldWorker->id,
            'reported_at'           => now(),
        ]);
    }

    public function test_monitoring_checkpoint_renders_packing_list_progress_for_all_four_steps(): void
    {
        $response = $this->actingAs($this->supervisor)
            ->get("/monitoring-checkpoint/{$this->session->assignment_no}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('MonitoringCheckpoint/CheckpointDetail')
            ->where('canEditAllocation', true)
            ->has('shipment.steps', 4)
            ->where('shipment.steps.0.packingListProgress.overall.percentage', 40)
            ->where('shipment.steps.0.packingListProgress.items.0.done_quantity', 400)
            ->where('shipment.steps.0.packingListProgress.items.0.remaining_quantity', 600)
            ->where('shipment.steps.0.packingListProgress.movements.0.allocation_locked', true)
            ->where('shipment.steps.0.packingListProgress.movements.0.progress_percent', 80)
            ->where('shipment.steps.1.packingListProgress.overall.percentage', 0)
            ->where('shipment.steps.2.packingListProgress.overall.percentage', 0)
            ->where('shipment.steps.3.packingListProgress.overall.percentage', 0)
        );

        // Staff sees read-only view (canEditAllocation = false)
        $staffResponse = $this->actingAs($this->staff)
            ->get("/monitoring-checkpoint/{$this->session->assignment_no}");

        $staffResponse->assertOk();
        $staffResponse->assertInertia(fn (Assert $page) => $page
            ->component('MonitoringCheckpoint/CheckpointDetail')
            ->where('canEditAllocation', false)
        );
    }

    public function test_kelola_sesi_show_renders_packing_list_progress_per_stage(): void
    {
        $response = $this->actingAs($this->superAdmin)
            ->get("/sesi-pekerja/{$this->session->id}");

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('KelolaSesi/Show')
            ->where('canEditAllocation', true)
            ->has('session.stages', 4)
            ->where('session.stages.0.packing_list_progress.overall.percentage', 40)
            ->where('session.stages.0.packing_list_progress.items.0.item_name', 'Batu Bara Thermal GAR 4200')
            ->where('session.stages.3.packing_list_progress.checkpoint_sequence', 4)
        );

        // Supervisor can also open detail session to monitor & edit allocations
        $supResponse = $this->actingAs($this->supervisor)
            ->get("/sesi-pekerja/{$this->session->id}");

        $supResponse->assertOk();
        $supResponse->assertInertia(fn (Assert $page) => $page
            ->component('KelolaSesi/Show')
            ->where('canEditAllocation', true)
        );
    }

    public function test_admin_and_supervisor_can_update_locked_allocation_via_web_and_activity_log_records_it(): void
    {
        // Supervisor updates allocation even though movement already has report + quantity_log
        $supRes = $this->actingAs($this->supervisor)
            ->patchJson("/sesi-pekerja/{$this->session->id}/movements/{$this->barge->id}/allocation", [
                'allocated_quantity' => 650.5,
                'allocated_unit'     => 'MT',
            ]);

        $supRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.allocated_quantity', 650.5);

        $this->barge->refresh();
        $this->assertEquals(650.5, (float) $this->barge->allocated_quantity);

        // Activity log recorded the update
        $logExists = Activity::where('subject_type', Movement::class)
            ->where('subject_id', $this->barge->id)
            ->where('event', 'updated')
            ->exists();
        $this->assertTrue($logExists, 'Perubahan allocated_quantity wajib tercatat di Spatie activity_log.');

        // Super Admin can also update allocation
        $adminRes = $this->actingAs($this->superAdmin)
            ->patchJson("/sesi-pekerja/{$this->session->id}/movements/{$this->barge->id}/allocation", [
                'allocated_quantity' => 700,
                'allocated_unit'     => 'MT',
            ]);

        $adminRes->assertOk()
            ->assertJsonPath('data.allocated_quantity', 700);
    }

    public function test_staff_and_field_worker_cannot_update_allocation_via_web(): void
    {
        $this->actingAs($this->staff)
            ->patchJson("/sesi-pekerja/{$this->session->id}/movements/{$this->barge->id}/allocation", [
                'allocated_quantity' => 999,
            ])
            ->assertForbidden();

        $this->actingAs($this->fieldWorker)
            ->patchJson("/sesi-pekerja/{$this->session->id}/movements/{$this->barge->id}/allocation", [
                'allocated_quantity' => 999,
            ])
            ->assertForbidden();

        $this->barge->refresh();
        $this->assertEquals(500.0, (float) $this->barge->allocated_quantity);
    }
}

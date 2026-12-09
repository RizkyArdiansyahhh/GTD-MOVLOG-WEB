<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReportTemplateManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staffUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->customer = Customer::create([
            'company_name' => 'PT Test Logistik Kalimantan',
            'pic_name'     => 'Budi Logistik',
            'email'        => 'budi@logistik.com',
            'phone'        => '081299998888',
        ]);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->staffUser = User::factory()->create(['status' => UserStatus::Active->value]);
        $this->staffUser->assignRole(UserRole::Staff->value);
    }

    /** TEST 1: Super Admin can view the read-only SOP report templates catalog */
    public function test_super_admin_can_view_report_templates_index(): void
    {
        $response = $this->actingAs($this->superAdmin)->get('/template-laporan');

        $response->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('TemplateLaporan/Index')
                ->has('templates', 4)
                ->has('checkpoints', 4)
                ->where('templates.0.is_locked', true)
                ->has('templates.0.actions')
            );
    }

    /** TEST 2: Write routes (POST, PUT, DELETE, create, edit) are disabled to protect SOP integrity */
    public function test_write_routes_for_report_templates_are_disabled(): void
    {
        $template = ReportTemplate::firstOrFail();

        $this->actingAs($this->superAdmin)
            ->get('/template-laporan/create')
            ->assertStatus(404);

        $this->actingAs($this->superAdmin)
            ->get("/template-laporan/{$template->id}/edit")
            ->assertStatus(404);

        $this->actingAs($this->superAdmin)
            ->post('/template-laporan', ['name' => 'Should Not Exist'])
            ->assertStatus(405);

        $this->actingAs($this->superAdmin)
            ->put("/template-laporan/{$template->id}", ['name' => 'Should Not Update'])
            ->assertStatus(404);

        $this->actingAs($this->superAdmin)
            ->delete("/template-laporan/{$template->id}")
            ->assertStatus(404);
    }

    /** TEST 3: Session checkpoint captures immutable SOP snapshot from seeded master template */
    public function test_session_checkpoint_captures_seeded_sop_template_snapshot(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->superAdmin->id,
            'assignment_no'  => 'SES-SNAP-IMMUTABLE',
            'cargo_name'     => 'Excavator 100T',
            'total_quantity' => 1,
            'unit'           => 'unit',
            'status'         => ShippingSessionStatus::PENDING,
        ]);

        app(SessionCheckpointService::class)->createCheckpointsForSession($session, [
            'pic_user_id' => $this->superAdmin->id,
        ]);

        $step1Checkpoint = SessionCheckpoint::where('shipping_session_id', $session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $snapshot = $step1Checkpoint->template_snapshot;
        $this->assertNotNull($snapshot);
        $this->assertNotEmpty($snapshot['actions']);
        $this->assertNotEmpty($snapshot['fields']);
        $this->assertNotEmpty($snapshot['photo_slots']);
    }

    /** TEST 4: Non Super Admin cannot access report templates catalog */
    public function test_non_super_admin_cannot_access_report_templates(): void
    {
        $this->actingAs($this->staffUser)
            ->get('/template-laporan')
            ->assertStatus(403);
    }
}

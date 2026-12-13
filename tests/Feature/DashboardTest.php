<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->get('/');
        $response->assertRedirect('/login');
    }

    public function test_customer_is_redirected_to_customer_dashboard(): void
    {
        $customerUser = User::factory()->create([
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $customerUser->assignRole(UserRole::Customer->value);

        $response = $this->actingAs($customerUser)->get('/');
        $response->assertRedirect(route('customer.dashboard'));
    }

    public function test_authenticated_user_can_view_dashboard_with_operational_props(): void
    {
        $user = User::factory()->create([
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $user->assignRole(UserRole::SuperAdmin->value);

        $response = $this->actingAs($user)->get('/');

        $response->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Index', false)
                ->has('stats', fn (Assert $s) => $s
                    ->has('total_users')
                    ->has('total_shipments')
                    ->has('active_drivers')
                    ->has('pending_deliveries')
                    ->has('in_transit_shipments')
                    ->has('pending_shipments')
                )
                ->has('recentSessions')
                ->has('recent_shipments')
                ->has('masterCheckpoints')
                ->has('shipment_trends')
                ->has('trend_meta')
                ->has('checkpoint_pipeline')
                ->has('operational_kpis', fn (Assert $kpi) => $kpi
                    ->has('active_shipments')
                    ->has('pending_documents')
                    ->has('pending_assignments')
                    ->has('active_movements')
                    ->has('total_quantity')
                    ->has('quantity_unit')
                    ->has('delivered_count')
                    ->has('total_count')
                    ->has('delivery_rate')
                )
                ->has('operational_pipeline')
                ->has('operational_shipments')
                ->has('operational_feed')
                ->has('operational_alerts', fn (Assert $alerts) => $alerts
                    ->has('pending_documents')
                    ->has('pending_assignments')
                    ->has('unassigned_sessions')
                    ->has('unassigned_count')
                )
            );
    }

    public function test_internal_roles_can_access_dashboard(): void
    {
        foreach ([UserRole::SuperAdmin->value, UserRole::Staff->value, UserRole::Supervisor->value] as $role) {
            $user = User::factory()->create([
                'status' => UserStatus::Active->value,
                'email_verified_at' => now(),
            ]);
            $user->assignRole($role);

            $this->actingAs($user)->get('/')->assertOk();
        }
    }

    public function test_dashboard_trend_filters_and_kpis_aggregate_accurately(): void
    {
        $admin = User::factory()->create([
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole(UserRole::SuperAdmin->value);

        $customer = Customer::create([
            'company_name' => 'PT Dashboard Filter',
            'pic_name' => 'Ani',
            'email' => 'ani@dashboard.test',
            'phone' => '081234567890',
        ]);

        $cp1 = Checkpoint::orderBy('sequence')->first();

        $session = ShippingSession::create([
            'customer_id' => $customer->id,
            'created_by' => $admin->id,
            'assignment_no' => 'TRK-DASH-001',
            'cargo_name' => 'Batu Bara',
            'total_quantity' => 2500,
            'unit' => 'MT',
            'status' => ShippingSessionStatus::DELIVERED,
            'current_checkpoint_id' => $cp1?->id,
        ]);
        $session->forceFill(['created_at' => now()->setDate(2026, 3, 10)])->saveQuietly();

        // Filter to March 2026 (harian)
        $response = $this->actingAs($admin)->get('/?trend_mode=harian&trend_year=2026&trend_month=3');

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('trend_meta.mode', 'harian')
                ->where('trend_meta.year', 2026)
                ->where('trend_meta.month', 3)
                ->where('trend_meta.filtered', true)
                ->where('operational_kpis.total_count', 1)
                ->where('operational_kpis.delivered_count', 1)
                ->where('operational_kpis.delivery_rate', 100)
                ->where('operational_kpis.total_quantity', 2500)
            );
    }

    public function test_unassigned_alerts_respect_multi_pic_table(): void
    {
        $admin = User::factory()->create([
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole(UserRole::SuperAdmin->value);

        $worker = User::factory()->create([
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $worker->assignRole(UserRole::FieldWorker->value);

        $customer = Customer::create([
            'company_name' => 'PT Multi PIC',
            'pic_name' => 'Budi',
            'email' => 'budi@multipic.test',
            'phone' => '081234567891',
        ]);

        $cp = Checkpoint::orderBy('sequence')->first();

        $session = ShippingSession::create([
            'customer_id' => $customer->id,
            'created_by' => $admin->id,
            'assignment_no' => 'TRK-PIC-001',
            'cargo_name' => 'Nikel',
            'total_quantity' => 100,
            'unit' => 'MT',
            'status' => ShippingSessionStatus::IN_TRANSIT,
            'current_checkpoint_id' => $cp->id,
        ]);

        $sc = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id' => $cp->id,
            'pic_user_id' => null,
            'status' => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $sc->id,
            'user_id' => $worker->id,
            'responsibility_scope' => 'ALL',
            'is_primary' => false,
            'assigned_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get('/');

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('operational_alerts.unassigned_count', 0)
            );
    }
}

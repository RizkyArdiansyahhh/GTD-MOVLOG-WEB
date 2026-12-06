<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\ShippingSession;
use App\Models\User;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebDashboardAutoRefreshTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);

        $this->admin = User::factory()->create([
            'status' => UserStatus::Active->value,
        ]);
        $this->admin->assignRole(UserRole::SuperAdmin->value);

        $this->customer = Customer::create([
            'company_name' => 'PT Nickel Resource Mining',
            'pic_name'     => 'Budi Test',
            'email'        => 'budi@test.com',
            'phone'        => '08123456789',
        ]);
    }

    private function inertiaHeaders(string $component, string $partialData): array
    {
        $manifest = public_path('build/manifest.json');
        $version = file_exists($manifest) ? hash_file('xxh128', $manifest) : '';

        return [
            'X-Inertia'                   => 'true',
            'X-Inertia-Version'           => (string) $version,
            'X-Inertia-Partial-Component' => $component,
            'X-Inertia-Partial-Data'      => $partialData,
        ];
    }

    public function test_kelola_sesi_show_supports_partial_reload_for_session(): void
    {
        $session = ShippingSession::create([
            'assignment_no'    => 'TRK-REFRESH-001',
            'customer_id'      => $this->customer->id,
            'created_by'       => $this->admin->id,
            'cargo_name'       => 'Nickel Ore Grade A',
            'total_quantity'   => 5000,
            'unit'             => 'TON',
            'status'           => ShippingSessionStatus::IN_TRANSIT,
        ]);

        // Simulating Inertia.js partial reload request
        $response = $this->actingAs($this->admin)->get(
            "/sesi-pekerja/{$session->id}",
            $this->inertiaHeaders('KelolaSesi/Show', 'session')
        );

        $response->assertStatus(200);
        $response->assertHeader('X-Inertia', 'true');

        $data = $response->json();
        $this->assertArrayHasKey('props', $data);
        $this->assertArrayHasKey('session', $data['props']);
        $this->assertEquals('TRK-REFRESH-001', $data['props']['session']['sessionId']);
        // Verify partial reload omits non-requested props
        $this->assertArrayNotHasKey('fieldWorkers', $data['props']);
    }

    public function test_kelola_sesi_index_supports_partial_reload_for_sessions(): void
    {
        ShippingSession::create([
            'assignment_no'    => 'TRK-INDEX-001',
            'customer_id'      => $this->customer->id,
            'created_by'       => $this->admin->id,
            'cargo_name'       => 'Nickel Ore',
            'total_quantity'   => 1000,
            'unit'             => 'TON',
            'status'           => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $response = $this->actingAs($this->admin)->get(
            '/sesi-pekerja',
            $this->inertiaHeaders('KelolaSesi/Index', 'sessions')
        );

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertArrayHasKey('props', $data);
        $this->assertArrayHasKey('sessions', $data['props']);
        $this->assertArrayNotHasKey('fieldWorkers', $data['props']);
    }

    public function test_monitoring_checkpoint_supports_partial_reload_for_shipments(): void
    {
        ShippingSession::create([
            'assignment_no'    => 'TRK-MON-001',
            'customer_id'      => $this->customer->id,
            'created_by'       => $this->admin->id,
            'cargo_name'       => 'Nickel Ore',
            'total_quantity'   => 2500,
            'unit'             => 'TON',
            'status'           => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $response = $this->actingAs($this->admin)->get(
            '/monitoring-checkpoint',
            $this->inertiaHeaders('MonitoringCheckpoint/MonitoringCheckpoint', 'shipments')
        );

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertArrayHasKey('props', $data);
        $this->assertArrayHasKey('shipments', $data['props']);
        $this->assertCount(1, $data['props']['shipments']);
        $this->assertEquals('TRK-MON-001', $data['props']['shipments'][0]['assignmentNo']);
    }

    public function test_monitoring_checkpoint_detail_supports_partial_reload_for_shipment(): void
    {
        $session = ShippingSession::create([
            'assignment_no'    => 'TRK-DETAIL-001',
            'customer_id'      => $this->customer->id,
            'created_by'       => $this->admin->id,
            'cargo_name'       => 'Nickel Ore',
            'total_quantity'   => 2500,
            'unit'             => 'TON',
            'status'           => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $response = $this->actingAs($this->admin)->get(
            "/monitoring-checkpoint/{$session->assignment_no}",
            $this->inertiaHeaders('MonitoringCheckpoint/CheckpointDetail', 'shipment')
        );

        $response->assertStatus(200);
        $data = $response->json();
        $this->assertArrayHasKey('props', $data);
        $this->assertArrayHasKey('shipment', $data['props']);
        $this->assertEquals('TRK-DETAIL-001', $data['props']['shipment']['assignmentNo']);
    }

    public function test_unauthenticated_user_cannot_access_dashboard_polling(): void
    {
        $response = $this->get(
            '/sesi-pekerja',
            $this->inertiaHeaders('KelolaSesi/Index', 'sessions')
        );

        // Expect redirect to login (302) or 401 unauthenticated
        $this->assertTrue(in_array($response->getStatusCode(), [302, 401, 403]));
    }
}

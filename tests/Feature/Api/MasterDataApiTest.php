<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Berth;
use App\Models\Driver;
use App\Models\StorageLocation;
use App\Models\Truck;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MasterDataApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->user = User::factory()->create([
            'status' => UserStatus::Active->value,
        ]);
        $this->user->assignRole(UserRole::Staff->value);
    }

    public function test_can_fetch_active_barges_list(): void
    {
        Barge::create(['name' => 'TB. Test 01', 'capacity_ton' => 3500.00, 'status' => 'active']);
        Barge::create(['name' => 'TB. Inactive', 'capacity_ton' => 1000.00, 'status' => 'inactive']);

        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/master/barges');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('TB. Test 01', $data[0]['name']);
        $this->assertEquals(3500.00, $data[0]['capacity_ton']);
    }

    public function test_can_fetch_active_berths_list(): void
    {
        Berth::create(['name' => 'Dermaga 01', 'port_name' => 'Pelindo Balikpapan', 'status' => 'active']);

        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/master/berths');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('Dermaga 01', $data[0]['name']);
    }

    public function test_can_fetch_active_storage_locations(): void
    {
        StorageLocation::create(['name' => 'Yard A', 'area_code' => 'YA-01', 'status' => 'active']);

        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/master/storage-locations');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('Yard A', $data[0]['name']);
    }

    public function test_can_fetch_active_trucks(): void
    {
        Truck::create(['license_plate' => 'B 1234 CD', 'capacity_ton' => 20.00, 'status' => 'active']);

        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/master/trucks');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('B 1234 CD', $data[0]['license_plate']);
    }

    public function test_can_fetch_active_drivers(): void
    {
        Driver::create(['name' => 'Supir Mantap', 'phone' => '081234567890', 'status' => 'active']);

        $res = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/master/drivers');
        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertSame('Supir Mantap', $data[0]['name']);
    }

    public function test_unauthenticated_request_is_rejected(): void
    {
        $res = $this->getJson('/api/v1/master/barges');
        $res->assertStatus(401);
    }
}

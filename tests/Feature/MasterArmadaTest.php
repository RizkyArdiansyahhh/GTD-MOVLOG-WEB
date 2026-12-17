<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Truck;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MasterArmadaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->seed(RoleSeeder::class);
    }

    private function createUserWithRole(string $role): User
    {
        $user = User::factory()->create(['status' => UserStatus::Active->value]);
        $user->assignRole($role);

        return $user;
    }

    public function test_super_admin_and_staff_can_view_master_armada_page(): void
    {
        $superAdmin = $this->createUserWithRole(UserRole::SuperAdmin->value);
        $staff = $this->createUserWithRole(UserRole::Staff->value);

        $this->actingAs($superAdmin)
            ->get('/master-armada')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('MasterArmada/Index')
                ->has('barges')
                ->has('trucks')
            );

        $this->actingAs($staff)
            ->get('/master-armada')
            ->assertOk();
    }

    public function test_supervisor_and_field_worker_cannot_access_master_armada(): void
    {
        $supervisor = $this->createUserWithRole(UserRole::Supervisor->value);
        $fieldWorker = $this->createUserWithRole(UserRole::FieldWorker->value);

        $this->actingAs($supervisor)->get('/master-armada')->assertForbidden();
        $this->actingAs($fieldWorker)->get('/master-armada')->assertForbidden();

        $this->actingAs($supervisor)->post('/master-armada/barges', ['name' => 'TB. Test'])->assertForbidden();
        $this->actingAs($fieldWorker)->post('/master-armada/trucks', ['license_plate' => 'B 1234 XY'])->assertForbidden();
    }

    public function test_staff_can_create_update_and_toggle_barge_and_duplicate_is_rejected(): void
    {
        $staff = $this->createUserWithRole(UserRole::Staff->value);

        // Create barge with empty capacity_ton (coerced to 0)
        $this->actingAs($staff)
            ->post('/master-armada/barges', [
                'name'         => 'TB. Nusantara 01',
                'call_sign'    => 'YD1234',
                'capacity_ton' => '',
                'status'       => 'active',
            ])
            ->assertRedirect('/master-armada');

        $barge = Barge::where('name', 'TB. Nusantara 01')->firstOrFail();
        $this->assertSame('YD1234', $barge->call_sign);
        $this->assertSame('0.00', (string) $barge->capacity_ton);
        $this->assertSame('active', $barge->status);

        // Duplicate name rejected
        $this->actingAs($staff)
            ->post('/master-armada/barges', [
                'name' => 'TB. Nusantara 01',
            ])
            ->assertSessionHasErrors('name');

        // Update barge
        $this->actingAs($staff)
            ->put("/master-armada/barges/{$barge->id}", [
                'name'         => 'TB. Nusantara 01A',
                'call_sign'    => 'YD9999',
                'capacity_ton' => 7500,
                'status'       => 'active',
            ])
            ->assertRedirect('/master-armada');

        $barge->refresh();
        $this->assertSame('TB. Nusantara 01A', $barge->name);
        $this->assertSame('7500.00', (string) $barge->capacity_ton);

        // Active barge appears in /master/barges dropdown
        $this->actingAs($staff)
            ->getJson('/master/barges')
            ->assertOk()
            ->assertJsonFragment(['name' => 'TB. Nusantara 01A']);

        // Toggle to inactive -> excluded from /master/barges dropdown
        $this->actingAs($staff)
            ->patch("/master-armada/barges/{$barge->id}/status")
            ->assertRedirect('/master-armada');

        $this->assertSame('inactive', $barge->fresh()->status);
        $this->actingAs($staff)
            ->getJson('/master/barges')
            ->assertOk()
            ->assertJsonMissing(['name' => 'TB. Nusantara 01A']);
    }

    public function test_super_admin_can_create_update_and_toggle_truck_and_duplicate_is_rejected(): void
    {
        $superAdmin = $this->createUserWithRole(UserRole::SuperAdmin->value);

        $this->actingAs($superAdmin)
            ->post('/master-armada/trucks', [
                'license_plate' => 'b 9123 xyz',
                'brand_model'   => 'Hino Ranger',
                'vendor_name'   => 'PT Trans Log',
                'capacity_ton'  => 25,
                'status'        => 'active',
            ])
            ->assertRedirect('/master-armada');

        $truck = Truck::where('license_plate', 'B 9123 XYZ')->firstOrFail();
        $this->assertSame('Hino Ranger', $truck->brand_model);
        $this->assertSame('PT Trans Log', $truck->vendor_name);
        $this->assertSame('25.00', (string) $truck->capacity_ton);

        // Duplicate license_plate rejected (case-insensitive via normalization)
        $this->actingAs($superAdmin)
            ->post('/master-armada/trucks', [
                'license_plate' => 'b 9123 xyz',
            ])
            ->assertSessionHasErrors('license_plate');

        // Update truck
        $this->actingAs($superAdmin)
            ->put("/master-armada/trucks/{$truck->id}", [
                'license_plate' => 'B 9123 ABC',
                'brand_model'   => 'Mitsubishi Fuso',
                'vendor_name'   => 'PT Trans Log',
                'capacity_ton'  => 30,
                'status'        => 'maintenance',
            ])
            ->assertRedirect('/master-armada');

        $truck->refresh();
        $this->assertSame('B 9123 ABC', $truck->license_plate);
        $this->assertSame('maintenance', $truck->status);

        // Maintenance truck excluded from active dropdown
        $this->actingAs($superAdmin)
            ->getJson('/master/trucks')
            ->assertOk()
            ->assertJsonMissing(['license_plate' => 'B 9123 ABC']);

        // Toggle back to active -> included in dropdown
        $this->actingAs($superAdmin)
            ->patch("/master-armada/trucks/{$truck->id}/status")
            ->assertRedirect('/master-armada');

        $this->assertSame('active', $truck->fresh()->status);
        $this->actingAs($superAdmin)
            ->getJson('/master/trucks')
            ->assertOk()
            ->assertJsonFragment(['license_plate' => 'B 9123 ABC']);
    }
}

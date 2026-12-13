<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\InternalNotificationService;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\DocumentTypeSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class InternalNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;
    private User $staff;
    private User $supervisor;
    private User $fieldWorker;
    private User $inactiveStaff;
    private User $customerUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.testing.ensure_pages_exist' => false]);

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(DocumentTypeSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->superAdmin = User::factory()->create(['status' => UserStatus::Active->value, 'email_verified_at' => now()]);
        $this->superAdmin->assignRole(UserRole::SuperAdmin->value);

        $this->staff = User::factory()->create(['status' => UserStatus::Active->value, 'email_verified_at' => now()]);
        $this->staff->assignRole(UserRole::Staff->value);

        $this->supervisor = User::factory()->create(['status' => UserStatus::Active->value, 'email_verified_at' => now()]);
        $this->supervisor->assignRole(UserRole::Supervisor->value);

        $this->fieldWorker = User::factory()->create(['status' => UserStatus::Active->value, 'email_verified_at' => now()]);
        $this->fieldWorker->assignRole(UserRole::FieldWorker->value);

        $this->inactiveStaff = User::factory()->create(['status' => UserStatus::Inactive->value, 'email_verified_at' => now()]);
        $this->inactiveStaff->assignRole(UserRole::Staff->value);

        $this->customer = Customer::create([
            'company_name' => 'PT Customer Notif',
            'pic_name'     => 'Hendra',
            'email'        => 'hendra@notif.test',
            'phone'        => '081234567899',
        ]);

        $this->customerUser = User::factory()->create([
            'customer_id'       => $this->customer->id,
            'status'            => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);
        $this->customerUser->assignRole(UserRole::Customer->value);
    }

    public function test_document_finalize_notifies_verifiers_and_not_customer_or_inactive(): void
    {
        $asgRef = 'ASG-NOTIF-001';
        $types = DocumentType::orderBy('id')->take(5)->get();

        foreach ($types as $type) {
            Document::create([
                'assignment_no_ref' => $asgRef,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $type->id,
                'document_data'     => ['number' => 'DOC-' . $type->id],
                'file_name'         => "doc_{$type->id}.pdf",
                'file_path'         => "pdf_dokumen/{$asgRef}/doc_{$type->id}.pdf",
                'status'            => DocumentStatus::DRAFT->value,
                'uploaded_by'       => $this->staff->id,
            ]);
        }

        $response = $this->actingAs($this->staff)->post("/submit-berkas/{$asgRef}/finalize");
        $response->assertRedirect(route('submit-berkas.index'));

        $this->assertEquals(1, $this->supervisor->notifications()->get()->where('data.type', 'document_submitted')->count());
        $this->assertEquals(1, $this->superAdmin->notifications()->get()->where('data.type', 'document_submitted')->count());
        $this->assertEquals(0, $this->staff->notifications()->get()->where('data.type', 'document_submitted')->count());
        $this->assertEquals(0, $this->customerUser->notifications()->count());
        $this->assertEquals(0, $this->inactiveStaff->notifications()->count());
    }

    public function test_document_rejection_notifies_verifiers_and_internal_uploader_not_customer(): void
    {
        $docType = DocumentType::first();

        $doc = Document::create([
            'assignment_no_ref' => 'ASG-REJ-001',
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $docType->id,
            'document_data'     => ['number' => 'BL-REJ-1'],
            'file_name'         => 'bl_rej.pdf',
            'file_path'         => 'pdf_dokumen/ASG-REJ-001/bl_rej.pdf',
            'status'            => DocumentStatus::PENDING->value,
            'uploaded_by'       => $this->staff->id,
        ]);

        $response = $this->actingAs($this->supervisor)->post("/verifikasi-berkas/{$doc->id}/reject", [
            'notes' => 'Stamp missing',
        ]);
        $response->assertRedirect();

        $this->assertEquals(1, $this->staff->notifications()->get()->where('data.type', 'document_rejected')->count());
        $this->assertEquals(1, $this->supervisor->notifications()->get()->where('data.type', 'document_rejected')->count());
        $this->assertEquals(1, $this->superAdmin->notifications()->get()->where('data.type', 'document_rejected')->count());
        $this->assertEquals(0, $this->customerUser->notifications()->count());
    }

    public function test_verifying_all_five_documents_notifies_session_owners_once(): void
    {
        $asgRef = 'ASG-READY-001';
        $types = DocumentType::orderBy('id')->take(5)->get();
        $docs = collect();

        foreach ($types as $type) {
            $docData = ['documentDetail' => ['number' => 'N-' . $type->id]];
            if ($type->name === 'Commercial Invoice') {
                $docData = [
                    'cargoDetail'     => [['descriptionOfGoods' => 'Nickel Ore', 'quantityOfGoods' => 100]],
                    'totalQuantity'   => ['totalGoods' => 100, 'totalGoodsUnit' => 'MT'],
                    'transportDetail' => ['portOfLoading' => 'Pomalaa', 'portOfDischarge' => 'Morowali'],
                ];
            }

            $docs->push(Document::create([
                'assignment_no_ref' => $asgRef,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $type->id,
                'document_data'     => $docData,
                'file_name'         => "doc_{$type->id}.pdf",
                'file_path'         => "pdf_dokumen/{$asgRef}/doc_{$type->id}.pdf",
                'status'            => DocumentStatus::PENDING->value,
                'uploaded_by'       => $this->staff->id,
            ]));
        }

        foreach ($docs as $doc) {
            $this->actingAs($this->supervisor)->post("/verifikasi-berkas/{$doc->id}/verify")->assertRedirect();
        }

        $this->assertDatabaseHas('shipping_sessions', ['assignment_no' => $asgRef]);
        $this->assertEquals(1, $this->staff->notifications()->get()->where('data.type', 'session_ready')->count());
        $this->assertEquals(1, $this->superAdmin->notifications()->get()->where('data.type', 'session_ready')->count());
        $this->assertEquals(0, $this->supervisor->notifications()->get()->where('data.type', 'session_ready')->count());
        $this->assertEquals(0, $this->inactiveStaff->notifications()->count());
    }

    public function test_stage_assignment_notifies_worker_and_prevents_duplicate_on_reassign(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->staff->id,
            'assignment_no'  => 'SES-ASSIGN-001',
            'cargo_name'     => 'Excavator',
            'total_quantity' => 1,
            'unit'           => 'Unit',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $cp = Checkpoint::orderBy('sequence')->first();
        $sc = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cp->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $service = app(SessionCheckpointService::class);
        $service->assignCheckpoint($sc, $this->fieldWorker->id);
        $this->assertEquals(1, $this->fieldWorker->notifications()->get()->where('data.type', 'stage_assigned')->count());

        // Re-assigning the exact same PIC must not create a duplicate notification
        $service->assignCheckpoint($sc->fresh(), $this->fieldWorker->id);
        $this->assertEquals(1, $this->fieldWorker->notifications()->get()->where('data.type', 'stage_assigned')->count());
    }

    public function test_stage_completed_notifies_monitors_and_next_multi_pics_without_duplicates(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->staff->id,
            'assignment_no'  => 'SES-STAGE-001',
            'cargo_name'     => 'Coal',
            'total_quantity' => 500,
            'unit'           => 'MT',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $cps = Checkpoint::orderBy('sequence')->take(2)->get();
        $sc1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cps[0]->id,
            'pic_user_id'         => $this->fieldWorker->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
            'actual_finish'       => now(),
        ]);

        $nextWorker = User::factory()->create(['status' => UserStatus::Active->value, 'email_verified_at' => now()]);
        $nextWorker->assignRole(UserRole::FieldWorker->value);

        $sc2 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $cps[1]->id,
            'pic_user_id'         => $this->staff->id, // staff is also a monitor -> must receive only 1 notification
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
            'actual_start'        => now(),
        ]);

        SessionCheckpointPic::create([
            'session_checkpoint_id' => $sc2->id,
            'user_id'               => $nextWorker->id,
            'responsibility_scope'  => 'ALL',
            'is_primary'            => false,
            'assigned_at'           => now(),
        ]);

        app(InternalNotificationService::class)->notifyStageCompleted($session, $sc1, $sc2);

        $this->assertEquals(1, $this->staff->notifications()->get()->where('data.type', 'stage_completed')->count());
        $this->assertEquals(1, $this->supervisor->notifications()->get()->where('data.type', 'stage_completed')->count());
        $this->assertEquals(1, $this->superAdmin->notifications()->get()->where('data.type', 'stage_completed')->count());
        $this->assertEquals(1, $nextWorker->notifications()->get()->where('data.type', 'stage_completed')->count());
        $this->assertEquals(0, $this->fieldWorker->notifications()->get()->where('data.type', 'stage_completed')->count());
        $this->assertEquals(0, $this->customerUser->notifications()->count());
    }

    public function test_internal_notification_endpoints_history_unread_mark_read_and_isolation(): void
    {
        app(InternalNotificationService::class)->notifyDocumentSubmitted('ASG-API-001', 5);

        // Inertia shares notifications with role-aware URL on Dashboard
        $this->actingAs($this->supervisor)->get('/')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('notifications.unread_count', 1)
                ->where('notifications.latest.0.type', 'document_submitted')
                ->where('notifications.latest.0.url', '/verifikasi-berkas/ASG-API-001')
            );

        // Fetch history & unread count
        $indexRes = $this->actingAs($this->supervisor)->getJson('/notifications');
        $indexRes->assertOk()
            ->assertJson(['success' => true, 'unread_count' => 1]);

        $notifId = $indexRes->json('notifications.0.id');

        // Customer is blocked from internal notification endpoints
        $this->actingAs($this->customerUser)->getJson('/notifications')->assertStatus(403);
        $this->actingAs($this->customerUser)->postJson("/notifications/{$notifId}/read")->assertStatus(403);
        $this->actingAs($this->customerUser)->postJson('/notifications/read-all')->assertStatus(403);

        // Another internal user cannot mark supervisor's notification as read
        $this->actingAs($this->superAdmin)->postJson("/notifications/{$notifId}/read")->assertStatus(404);

        // Supervisor marks single notification as read
        $this->actingAs($this->supervisor)->postJson("/notifications/{$notifId}/read")
            ->assertOk()
            ->assertJson(['success' => true, 'unread_count' => 0]);

        // Create two more for superAdmin and test mark-all-as-read
        app(InternalNotificationService::class)->notifyDocumentSubmitted('ASG-API-002', 2);
        $this->assertGreaterThanOrEqual(2, $this->superAdmin->unreadNotifications()->count());

        $this->actingAs($this->superAdmin)->postJson('/notifications/read-all')
            ->assertOk()
            ->assertJson(['success' => true, 'unread_count' => 0]);
        $this->assertEquals(0, $this->superAdmin->unreadNotifications()->count());

        // Field worker can access their own stage_assigned notification
        $this->actingAs($this->fieldWorker)->getJson('/notifications')->assertOk();
    }
}

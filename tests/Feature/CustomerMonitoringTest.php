<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\ReportType;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserStatus;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\DischargeSession;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\Movement;
use App\Models\PackingListItem;
use App\Models\QuantityLog;
use App\Models\Report;
use App\Models\ReportPhoto;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerMonitoringTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;
    private User $customerUser;
    private Customer $otherCustomer;
    private User $otherCustomerUser;
    private User $internalUser;
    private User $supervisorUser;

    /** @var array<int, Checkpoint> */
    private array $checkpoints = [];

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'customer']);
        Role::firstOrCreate(['name' => 'super-admin']);
        Role::firstOrCreate(['name' => 'supervisor']);
        Role::firstOrCreate(['name' => 'staff']);

        $uniq = uniqid();

        $this->customer = Customer::create([
            'company_name' => 'PT Customer Sync ' . $uniq,
            'pic_name'     => 'Client PIC',
            'email'        => "sync_{$uniq}@customer.test",
            'phone'        => '081111111111',
        ]);

        $this->customerUser = User::create([
            'customer_id'       => $this->customer->id,
            'name'              => 'Client User',
            'email'             => "sync_{$uniq}@customer.test",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->customerUser->assignRole('customer');

        $this->otherCustomer = Customer::create([
            'company_name' => 'PT Other Sync ' . $uniq,
            'pic_name'     => 'Other PIC',
            'email'        => "other_{$uniq}@customer.test",
            'phone'        => '082222222222',
        ]);

        $this->otherCustomerUser = User::create([
            'customer_id'       => $this->otherCustomer->id,
            'name'              => 'Other User',
            'email'             => "other_{$uniq}@customer.test",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->otherCustomerUser->assignRole('customer');

        $this->internalUser = User::create([
            'name'              => 'SECRET_FIELD_OFFICER_NAME',
            'email'             => "field_{$uniq}@gtd.local",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->internalUser->assignRole('super-admin');

        $this->supervisorUser = User::create([
            'name'              => 'SECRET_SUPERVISOR_NAME',
            'email'             => "spv_{$uniq}@gtd.local",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->checkpoints = [
            1 => Checkpoint::firstOrCreate(['sequence' => 1], ['name' => 'Kapal']),
            2 => Checkpoint::firstOrCreate(['sequence' => 2], ['name' => 'Tongkang']),
            3 => Checkpoint::firstOrCreate(['sequence' => 3], ['name' => 'Pelabuhan']),
            4 => Checkpoint::firstOrCreate(['sequence' => 4], ['name' => 'Site']),
        ];
    }

    public function test_customer_detail_excludes_restricted_data_and_all_documents_while_syncing_progress(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $session = ShippingSession::create([
            'customer_id'           => $this->customer->id,
            'created_by'            => $this->internalUser->id,
            'assignment_no'         => 'SYNC-001',
            'cargo_name'            => 'Excavator Batch',
            'total_quantity'        => 10,
            'unit'                  => 'UNIT',
            'cargo_type'            => 'COUNT',
            'origin'                => 'Surabaya',
            'destination'           => 'Balikpapan',
            'status'                => ShippingSessionStatus::IN_TRANSIT,
            'current_checkpoint_id' => $this->checkpoints[1]->id,
            'notes'                 => 'SECRET_INTERNAL_SESSION_NOTE',
            'finance_triggered_at'  => now(),
            'finance_triggered_by'  => $this->supervisorUser->id,
            'finance_notes'         => 'SECRET_FINANCE_NOTE',
        ]);

        $sc1 = SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $this->checkpoints[1]->id,
            'pic_user_id'         => $this->internalUser->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
            'actual_start'        => now()->subHours(6),
            'template_snapshot'   => ['secret_template_key' => 'SECRET_TEMPLATE_VALUE'],
        ]);

        $docTypeBl = DocumentType::firstOrCreate(['name' => 'Bill of Lading'], ['description' => 'BL']);
        $docTypeCi = DocumentType::firstOrCreate(['name' => 'Commercial Invoice'], ['description' => 'CI']);

        $verifiedDoc = Document::create([
            'assignment_no_ref'   => 'SYNC-001',
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $session->id,
            'document_type_id'    => $docTypeBl->id,
            'document_data'       => [
                'documentDetail' => ['number' => 'BL-CONTRACT-88'],
                'quantity'       => ['totalGrossWeight' => 125000, 'totalGrossWeightUnit' => 'kg'],
            ],
            'file_name'           => 'bl_verified_secret.pdf',
            'file_path'           => 'pdf_dokumen/SYNC-001/bl_verified_secret.pdf',
            'status'              => DocumentStatus::VERIFIED,
            'remarks'             => 'SECRET_DOC_REMARK',
            'uploaded_by'         => $this->internalUser->id,
            'verified_by'         => $this->supervisorUser->id,
            'verified_at'         => now()->subHour(),
        ]);

        Document::create([
            'assignment_no_ref'   => 'SYNC-001',
            'customer_id'         => $this->customer->id,
            'shipping_session_id' => $session->id,
            'document_type_id'    => $docTypeCi->id,
            'document_data'       => [
                'documentDetail' => ['shipmentContractNumber' => 'SECRET_UNVERIFIED_CONTRACT'],
            ],
            'file_name'           => 'ci_pending_secret.pdf',
            'file_path'           => 'pdf_dokumen/SYNC-001/ci_pending_secret.pdf',
            'status'              => DocumentStatus::PENDING,
            'remarks'             => 'SECRET_PENDING_REMARK',
            'uploaded_by'         => $this->internalUser->id,
        ]);

        $activeItem = PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 1,
            'item_name'           => 'Excavator PC200',
            'total_quantity'      => 10,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => true,
        ]);

        PackingListItem::create([
            'shipping_session_id' => $session->id,
            'line_no'             => 2,
            'item_name'           => 'SECRET_INACTIVE_ITEM',
            'total_quantity'      => 99,
            'unit'                => 'UNIT',
            'measure_type'        => PackingListItem::MEASURE_COUNT,
            'is_active'           => false,
        ]);

        $barge = Barge::create([
            'name'         => 'BG. Bahari 01',
            'status'       => 'active',
            'capacity_ton' => 3000,
        ]);

        $activeMovement = Movement::create([
            'session_checkpoint_id' => $sc1->id,
            'barge_id'              => $barge->id,
            'movement_name'         => 'BG. Bahari 01',
            'movement_type'         => MovementType::TRANSFER,
            'allocated_quantity'    => 10,
            'allocated_unit'        => 'UNIT',
            'sequence'              => 1,
            'status'                => MovementStatus::IN_PROGRESS,
            'created_by'            => $this->internalUser->id,
        ]);

        $cancelledMovement = Movement::create([
            'session_checkpoint_id' => $sc1->id,
            'barge_id'              => $barge->id,
            'movement_name'         => 'CANCELLED_BARGE_SECRET',
            'movement_type'         => MovementType::TRANSFER,
            'sequence'              => 2,
            'status'                => MovementStatus::CANCELLED,
            'cancelled_at'          => now(),
            'cancelled_by'          => $this->supervisorUser->id,
            'cancel_reason'         => 'SECRET_CANCEL_REASON',
            'created_by'            => $this->internalUser->id,
        ]);

        $template = ReportTemplate::firstOrCreate(
            ['name' => 'Test Template ' . uniqid()],
            [
                'checkpoint_id'          => $this->checkpoints[1]->id,
                'applies_to_report_type' => ReportType::Checkpoint,
            ]
        );

        $report = Report::create([
            'session_checkpoint_id' => $sc1->id,
            'movement_id'           => $activeMovement->id,
            'report_template_id'    => $template->id,
            'status'                => ReportStatus::DRAFT,
            'event_at'              => now()->subMinutes(30),
            'report_type'           => ReportType::Checkpoint,
            'description'           => 'SECRET_FIELD_REPORT_DESC',
            'latitude'              => -1.2345678,
            'longitude'             => 116.8765432,
            'created_by'            => $this->internalUser->id,
            'scope'                 => 'MOVEMENT',
        ]);

        // Store a genuine operational photo on private ('local') disk
        $privatePhotoFile = UploadedFile::fake()->image('kargo_mv.jpg', 100, 100);
        $privatePath = $privatePhotoFile->store('reports/photos', 'local');
        $allowedPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => 'foto_kargo_mv',
            'photo_url' => '/storage/' . $privatePath,
            'caption'   => 'Cargo loaded safely on vessel',
            'taken_at'  => now()->subMinutes(20),
        ]);

        // Store a fallback operational photo on public disk
        $publicPhotoFile = UploadedFile::fake()->image('lashing_tongkang.png', 100, 100);
        $publicPath = $publicPhotoFile->store('reports/photos', 'public');
        $publicAllowedPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => 'foto_lashing_tongkang',
            'photo_url' => '/storage/' . $publicPath,
            'caption'   => 'Barge lashing check',
            'taken_at'  => now()->subMinutes(15),
        ]);

        // Scanned document/ID photo MUST be blocked even if it's a valid PNG/JPG
        $simFile = UploadedFile::fake()->image('sim_supir.jpg', 100, 100);
        $simPath = $simFile->store('reports/photos', 'public');
        $simPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => 'foto_sim_supir',
            'photo_url' => '/storage/' . $simPath,
            'caption'   => 'SECRET_SIM_CAPTION',
            'taken_at'  => now()->subMinutes(10),
        ]);

        $suratJalanFile = UploadedFile::fake()->image('surat_jalan.jpg', 100, 100);
        $sjPath = $suratJalanFile->store('reports/photos', 'public');
        $sjPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => 'foto_surat_jalan_ttd_cap',
            'photo_url' => '/storage/' . $sjPath,
            'caption'   => 'SECRET_SURAT_JALAN',
            'taken_at'  => now()->subMinutes(10),
        ]);

        // Photo with null field_key MUST fail closed
        $unknownFile = UploadedFile::fake()->image('unknown.jpg', 100, 100);
        $unknownPath = $unknownFile->store('reports/photos', 'public');
        $unknownPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => null,
            'photo_url' => '/storage/' . $unknownPath,
            'caption'   => 'SECRET_UNKNOWN_PHOTO',
            'taken_at'  => now()->subMinutes(5),
        ]);

        // Photo from cancelled movement MUST be excluded
        $cancelledReport = Report::create([
            'session_checkpoint_id' => $sc1->id,
            'movement_id'           => $cancelledMovement->id,
            'report_template_id'    => $template->id,
            'status'                => ReportStatus::DRAFT,
            'event_at'              => now()->subMinutes(5),
            'report_type'           => ReportType::Checkpoint,
            'created_by'            => $this->internalUser->id,
            'scope'                 => 'MOVEMENT',
        ]);
        $cancelledPhotoFile = UploadedFile::fake()->image('cancelled_mv.jpg', 100, 100);
        $cancelledPath = $cancelledPhotoFile->store('reports/photos', 'public');
        $cancelledPhoto = ReportPhoto::create([
            'report_id' => $cancelledReport->id,
            'field_key' => 'foto_kargo_mv',
            'photo_url' => '/storage/' . $cancelledPath,
            'caption'   => 'SECRET_CANCELLED_PHOTO',
        ]);

        // Path traversal attempt
        $traversalPhoto = ReportPhoto::create([
            'report_id' => $report->id,
            'field_key' => 'foto_kargo_mv',
            'photo_url' => '/storage/../../.env.jpg',
            'caption'   => 'SECRET_TRAVERSAL',
        ]);

        $openDs = DischargeSession::create([
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $sc1->id,
            'movement_id'           => $activeMovement->id,
            'report_id'             => $report->id,
            'action_key'            => 'bongkar_mv',
            'session_number'        => 1,
            'status'                => DischargeSession::STATUS_CLOSED,
            'source'                => DischargeSession::SOURCE_SESSION_API,
            'version'               => 1,
            'started_at'            => now()->subHours(4),
            'ended_at'              => now()->subHours(2),
            'opened_by'             => $this->internalUser->id,
            'closed_by'             => $this->supervisorUser->id,
            'notes'                 => 'SECRET_DISCHARGE_NOTE',
            'client_event_id'       => 'ds-test-1-' . uniqid(),
        ]);

        DischargeSession::create([
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $sc1->id,
            'movement_id'           => $activeMovement->id,
            'report_id'             => $report->id,
            'action_key'            => 'bongkar_mv',
            'session_number'        => 2,
            'status'                => DischargeSession::STATUS_CLOSED,
            'source'                => DischargeSession::SOURCE_LEGACY_API,
            'version'               => 1,
            'started_at'            => now()->subHours(2),
            'opened_by'             => $this->internalUser->id,
            'voided_at'             => now()->subHour(),
            'voided_by'             => $this->supervisorUser->id,
            'void_reason'           => 'SECRET_VOID_REASON',
            'reopen_reason'         => 'SECRET_REOPEN_REASON',
            'client_event_id'       => 'ds-test-2-' . uniqid(),
        ]);

        QuantityLog::create([
            'shipping_session_id'   => $session->id,
            'session_checkpoint_id' => $sc1->id,
            'movement_id'           => $activeMovement->id,
            'packing_list_item_id'  => $activeItem->id,
            'report_id'             => $report->id,
            'discharge_session_id'  => $openDs->id,
            'action_key'            => 'bongkar_mv',
            'quantity'              => 4,
            'unit'                  => 'UNIT',
            'notes'                 => 'SECRET_QTY_LOG_NOTE',
            'reported_by'           => $this->internalUser->id,
            'reported_at'           => now()->subHours(3),
            'client_event_id'       => 'ql-test-1-' . uniqid(),
        ]);

        $response = $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}");
        $response->assertOk();
        $rawContent = (string) $response->getContent();

        // Restricted internal fields, employee identities, and ALL document info MUST NOT appear
        foreach ([
            'SECRET_FIELD_OFFICER_NAME',
            'SECRET_SUPERVISOR_NAME',
            'SECRET_INTERNAL_SESSION_NOTE',
            'SECRET_FINANCE_NOTE',
            'SECRET_TEMPLATE_VALUE',
            'SECRET_DOC_REMARK',
            'SECRET_PENDING_REMARK',
            'SECRET_UNVERIFIED_CONTRACT',
            'SECRET_INACTIVE_ITEM',
            'CANCELLED_BARGE_SECRET',
            'SECRET_CANCEL_REASON',
            'SECRET_FIELD_REPORT_DESC',
            'SECRET_DISCHARGE_NOTE',
            'SECRET_VOID_REASON',
            'SECRET_REOPEN_REASON',
            'SECRET_QTY_LOG_NOTE',
            'SECRET_SIM_CAPTION',
            'SECRET_SURAT_JALAN',
            'SECRET_UNKNOWN_PHOTO',
            'SECRET_CANCELLED_PHOTO',
            'SECRET_TRAVERSAL',
            '-1.2345678',
            '116.8765432',
            'bl_verified_secret.pdf',
            'ci_pending_secret.pdf',
            'pdf_dokumen',
            'Bill of Lading',
            'Commercial Invoice',
            'allocation_locked',
            'allocated_quantity',
            'tolerance_percent',
            'legacy_notes',
            'void_reason',
            'reopen_reason',
            'finance_notes',
            'template_snapshot',
            'field_key',
            'late_upload',
            '/storage/reports/photos',
        ] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $rawContent,
                "Restricted value '{$forbidden}' leaked into customer response!"
            );
        }

        $response->assertInertia(fn (Assert $page) => $page
            ->component('Customer/DetailShipment', false)
            ->missing('documents')
            ->where('shipment.assignment_no', 'SYNC-001')
            ->where('shipment.contract_no', 'BL-CONTRACT-88')
            ->where('shipment.customer_name', $this->customer->company_name)
            ->where('shipment.total_weight', '125000 kg')
            ->where('shipment.cargo_type', 'Unit / Count')
            ->where('shipment.completed_checkpoints', 0)
            ->where('shipment.total_checkpoints', 4)
            ->has('timeline', 4)
            ->missing('timeline.0.pic_name')
            ->where('timeline.0.stage_label', 'Vessel Loading')
            ->where('timeline.0.movements_total', 1)
            ->where('timeline.0.movements_completed', 0)
            ->where('timeline.0.movements.0.name', 'BG. Bahari 01')
            ->where('timeline.0.packing_list_progress.overall.percentage', 40)
            ->where('timeline.0.packing_list_progress.overall.done_quantity', 4)
            ->where('timeline.0.packing_list_progress.overall.total_quantity', 10)
            ->has('timeline.0.packing_list_progress.items', 1)
            ->where('timeline.0.discharge_summary.active_session_count', 1)
            ->where('timeline.0.discharge_summary.total_quantity', 4)
            ->has('timeline.0.discharge_summary.sessions', 1)
            ->where('timeline.0.discharge_summary.sessions.0.session_number', 1)
            ->has('operational_photos', 2)
            ->where('operational_photos.0.id', (string) $allowedPhoto->id)
            ->where('operational_photos.0.stage_label', 'Vessel Loading')
            ->where('operational_photos.0.url', "/customer/shipment/{$session->id}/photos/{$allowedPhoto->id}")
            ->where('operational_photos.1.id', (string) $publicAllowedPhoto->id)
            ->has('timeline.0.photos', 2)
        );

        // Authorized photo endpoint serves private & public allowed operational photos
        $okPrivate = $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$session->id}/photos/{$allowedPhoto->id}");
        $okPrivate->assertOk();
        $this->assertStringStartsWith('image/', (string) $okPrivate->headers->get('Content-Type'));
        $this->assertSame('nosniff', $okPrivate->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('private', (string) $okPrivate->headers->get('Cache-Control'));

        $okPublic = $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$session->id}/photos/{$publicAllowedPhoto->id}");
        $okPublic->assertOk();

        // Scanned docs, unknown keys, cancelled movement photos & traversal MUST be rejected (404)
        $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}/photos/{$simPhoto->id}")->assertNotFound();
        $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}/photos/{$sjPhoto->id}")->assertNotFound();
        $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}/photos/{$unknownPhoto->id}")->assertNotFound();
        $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}/photos/{$cancelledPhoto->id}")->assertNotFound();
        $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}/photos/{$traversalPhoto->id}")->assertNotFound();

        // Other company's customer CANNOT access these photos
        $this->actingAs($this->otherCustomerUser)
            ->get("/customer/shipment/{$session->id}/photos/{$allowedPhoto->id}")
            ->assertForbidden();

        // Customer CANNOT access internal document verification/download endpoints
        $this->actingAs($this->customerUser)->get('/verifikasi-berkas')->assertForbidden();
        $this->actingAs($this->customerUser)->get("/verifikasi-berkas/file/{$verifiedDoc->id}")->assertForbidden();
        $this->actingAs($this->customerUser)->get('/submit-berkas')->assertForbidden();
        $this->actingAs($this->customerUser)->get('/monitoring-barang')->assertForbidden();
    }

    public function test_customer_cannot_cross_reference_photo_from_another_shipment(): void
    {
        Storage::fake('local');

        $sessionA = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->internalUser->id,
            'assignment_no'  => 'CROSS-A',
            'cargo_name'     => 'Cargo A',
            'total_quantity' => 10,
            'unit'           => 'UNIT',
            'origin'         => 'A',
            'destination'    => 'B',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $sessionB = ShippingSession::create([
            'customer_id'    => $this->otherCustomer->id,
            'created_by'     => $this->internalUser->id,
            'assignment_no'  => 'CROSS-B',
            'cargo_name'     => 'Cargo B',
            'total_quantity' => 10,
            'unit'           => 'UNIT',
            'origin'         => 'C',
            'destination'    => 'D',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $scB = SessionCheckpoint::create([
            'shipping_session_id' => $sessionB->id,
            'checkpoint_id'       => $this->checkpoints[1]->id,
            'status'              => SessionCheckpointStatus::IN_PROGRESS,
        ]);

        $template = ReportTemplate::firstOrCreate(
            ['name' => 'Cross Template ' . uniqid()],
            [
                'checkpoint_id'          => $this->checkpoints[1]->id,
                'applies_to_report_type' => ReportType::Checkpoint,
            ]
        );

        $reportB = Report::create([
            'session_checkpoint_id' => $scB->id,
            'report_template_id'    => $template->id,
            'status'                => ReportStatus::DRAFT,
            'event_at'              => now(),
            'report_type'           => ReportType::Checkpoint,
            'created_by'            => $this->internalUser->id,
            'scope'                 => 'CHECKPOINT',
        ]);

        $file = UploadedFile::fake()->image('b_photo.jpg', 100, 100);
        $path = $file->store('reports/photos', 'local');
        $photoB = ReportPhoto::create([
            'report_id' => $reportB->id,
            'field_key' => 'foto_kargo_mv',
            'photo_url' => '/storage/' . $path,
            'caption'   => 'Other company cargo',
        ]);

        // Customer A tries using their own sessionA ID with Customer B's photoB ID -> 404
        $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$sessionA->id}/photos/{$photoB->id}")
            ->assertNotFound();

        // Customer A tries using Customer B's sessionB ID directly -> 403
        $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$sessionB->id}/photos/{$photoB->id}")
            ->assertForbidden();
    }

    public function test_monitoring_list_and_checkpoints_consistency_without_documents(): void
    {
        $session = ShippingSession::create([
            'customer_id'           => $this->customer->id,
            'created_by'            => $this->internalUser->id,
            'assignment_no'         => 'CONSIST-001',
            'cargo_name'            => 'Steel Pipes',
            'total_quantity'        => 500,
            'unit'                  => 'MT',
            'origin'                => 'Jakarta',
            'destination'           => 'Samarinda',
            'status'                => ShippingSessionStatus::IN_TRANSIT,
            'current_checkpoint_id' => $this->checkpoints[2]->id,
        ]);

        // Only 1 of 4 master checkpoints completed -> 25% consistently across list, checkpoints & detail
        SessionCheckpoint::create([
            'shipping_session_id' => $session->id,
            'checkpoint_id'       => $this->checkpoints[1]->id,
            'status'              => SessionCheckpointStatus::COMPLETED,
            'actual_start'        => now()->subDay(),
            'actual_finish'       => now()->subHours(12),
        ]);

        $this->actingAs($this->customerUser)
            ->get('/customer/monitoring-barang?search=CONSIST-001')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/MonitoringBarang', false)
                ->where('shipments.data.0.customer_name', $this->customer->company_name)
                ->where('shipments.data.0.progress_percent', 25)
                ->where('shipments.data.0.completed_checkpoints', 1)
                ->where('shipments.data.0.total_checkpoints', 4)
                ->missing('shipments.data.0.documents')
            );

        $this->actingAs($this->customerUser)
            ->get('/customer/checkpoints')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Checkpoint', false)
                ->missing('documents')
            );

        $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$session->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/DetailShipment', false)
                ->where('shipment.progress_percent', 25)
                ->where('shipment.completed_checkpoints', 1)
                ->where('shipment.total_checkpoints', 4)
                ->missing('documents')
            );
    }

    public function test_delivered_shipment_reports_100_percent_and_delivered_eta(): void
    {
        $session = ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->internalUser->id,
            'assignment_no'  => 'DELIV-001',
            'cargo_name'     => 'Cement Bulk',
            'total_quantity' => 200,
            'unit'           => 'MT',
            'origin'         => 'Gresik',
            'destination'    => 'Balikpapan',
            'status'         => ShippingSessionStatus::DELIVERED,
        ]);

        $response = $this->actingAs($this->customerUser)->get("/customer/shipment/{$session->id}");

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/DetailShipment', false)
            ->where('shipment.progress_percent', 100)
            ->where('shipment.eta', 'Delivered')
            ->missing('documents')
        );
    }

    public function test_invalid_status_filter_returns_empty_safely(): void
    {
        ShippingSession::create([
            'customer_id'    => $this->customer->id,
            'created_by'     => $this->internalUser->id,
            'assignment_no'  => 'SAFE-FILTER-01',
            'cargo_name'     => 'Coal',
            'total_quantity' => 100,
            'unit'           => 'MT',
            'origin'         => 'A',
            'destination'    => 'B',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $response = $this->actingAs($this->customerUser)
            ->get('/customer/monitoring-barang?status=invalid_injected_status');

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Customer/MonitoringBarang', false)
            ->has('shipments.data', 0)
        );
    }

    public function test_customer_cannot_access_other_company_or_internal_monitoring_routes(): void
    {
        $otherSession = ShippingSession::create([
            'customer_id'    => $this->otherCustomer->id,
            'created_by'     => $this->internalUser->id,
            'assignment_no'  => 'OTHER-CO-01',
            'cargo_name'     => 'Private Cargo',
            'total_quantity' => 50,
            'unit'           => 'MT',
            'origin'         => 'X',
            'destination'    => 'Y',
            'status'         => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $this->actingAs($this->customerUser)
            ->get("/customer/shipment/{$otherSession->id}")
            ->assertForbidden();

        $this->actingAs($this->customerUser)
            ->get('/monitoring-checkpoint')
            ->assertForbidden();

        $this->actingAs($this->customerUser)
            ->get("/monitoring-checkpoint/{$otherSession->assignment_no}")
            ->assertForbidden();

        // Internal monitoring remains intact for internal users
        $this->actingAs($this->internalUser)
            ->get('/monitoring-checkpoint')
            ->assertOk();

        $this->actingAs($this->internalUser)
            ->get("/monitoring-checkpoint/{$otherSession->assignment_no}")
            ->assertOk();
    }
}

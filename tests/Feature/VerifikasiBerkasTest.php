<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\DocumentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Customer;
use App\Models\Document;
use App\Models\DocumentType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VerifikasiBerkasTest extends TestCase
{
    use DatabaseTransactions;

    private User $supervisorUser;
    private User $customerUser;
    private Customer $customer;
    private DocumentType $docTypeBL;
    private DocumentType $docTypeINV;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'customer']);
        Role::firstOrCreate(['name' => 'supervisor']);
        Role::firstOrCreate(['name' => 'staff']);

        $uniq = uniqid();

        $this->customer = Customer::create([
            'company_name' => 'PT Test Logistik ' . $uniq,
            'pic_name'     => 'Budi Supervisor Test',
            'email'        => "cust_{$uniq}@test.com",
            'phone'        => '081299998888',
        ]);

        $this->customerUser = User::create([
            'customer_id'       => $this->customer->id,
            'name'              => 'Customer User ' . $uniq,
            'email'             => "customer_{$uniq}@test.com",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->customerUser->assignRole('customer');

        $this->supervisorUser = User::create([
            'name'              => 'Supervisor User ' . $uniq,
            'email'             => "supervisor_{$uniq}@test.com",
            'password'          => bcrypt('secret123'),
            'status'            => UserStatus::Active,
            'email_verified_at' => now(),
        ]);
        $this->supervisorUser->assignRole('supervisor');

        $this->seed(\Database\Seeders\DocumentTypeSeeder::class);

        $this->docTypeBL = DocumentType::find(1);
        $this->docTypeINV = DocumentType::find(2);
    }

    public function test_non_supervisor_cannot_access_verification_queue(): void
    {
        $response = $this->actingAs($this->customerUser)->get('/verifikasi-berkas');
        $response->assertStatus(403);
    }

    public function test_supervisor_sees_submitted_shipments_in_queue(): void
    {
        $asgPending = 'ASG-' . uniqid();
        $asgVerified = 'ASG-' . uniqid();
        $asgDraft = 'ASG-' . uniqid();

        // Create a PENDING document
        Document::create([
            'assignment_no_ref' => $asgPending,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => [
                'documentDetail' => ['number' => 'BL-PENDING-001', 'date' => '2026-08-28'],
                'shipper'        => ['name' => 'Shipper Corp'],
            ],
            'file_name'         => 'bl_pending.pdf',
            'file_path'         => 'documents/' . $asgPending . '/bl_pending.pdf',
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        // Create an already VERIFIED document (different assignment)
        Document::create([
            'assignment_no_ref' => $asgVerified,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeINV->id,
            'document_data'     => [
                'documentDetail' => ['number' => 'INV-VERIFIED-001', 'date' => '2026-08-28'],
            ],
            'file_name'         => 'inv_verified.pdf',
            'file_path'         => 'documents/' . $asgVerified . '/inv_verified.pdf',
            'status'            => DocumentStatus::VERIFIED,
            'uploaded_by'       => $this->customerUser->id,
            'verified_by'       => $this->supervisorUser->id,
            'verified_at'       => now(),
        ]);

        // Create an unsubmitted DRAFT document (different assignment)
        Document::create([
            'assignment_no_ref' => $asgDraft,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeINV->id,
            'document_data'     => [
                'documentDetail' => ['number' => 'INV-DRAFT-001', 'date' => '2026-08-28'],
            ],
            'file_name'         => 'inv_draft.pdf',
            'file_path'         => 'documents/' . $asgDraft . '/inv_draft.pdf',
            'status'            => DocumentStatus::DRAFT,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)->get('/verifikasi-berkas');

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VerifikasiBerkas/Index', false)
                ->has('documents')
                ->where('documents', function ($docs) use ($asgPending, $asgVerified, $asgDraft) {
                    $asgRefs = collect($docs)->pluck('assignmentNoRef');
                    return $asgRefs->contains($asgPending)
                        && $asgRefs->contains($asgVerified)
                        && !$asgRefs->contains($asgDraft);
                })
            );
    }

    public function test_supervisor_can_view_document_detail(): void
    {
        $asg = 'ASG-' . uniqid();

        $doc = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => [
                'documentDetail'  => ['number' => 'BL-SHOW-001', 'date' => '2026-08-28'],
                'shipper'         => ['name' => 'PT Sumber Makmur', 'address' => 'Jakarta', 'taxId' => '01.234'],
                'consignee'       => ['name' => 'PT Penerima Makmur', 'address' => 'Surabaya', 'taxId' => '05.678'],
                'transportDetail' => ['portOfLoading' => 'Tanjung Priok', 'portOfDischarge' => 'Tanjung Perak'],
            ],
            'file_name'         => 'bl_show.pdf',
            'file_path'         => 'documents/' . $asg . '/bl_show.pdf',
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)->get("/verifikasi-berkas/{$asg}");

        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VerifikasiBerkas/Show', false)
                ->where('contractNumber', $asg)
                ->has('documents', 1)
                ->where('documents.0.documentNumber', 'BL-SHOW-001')
                ->where('documents.0.status', 'Pending')
                ->where('documents.0.documentData.documentDetail.number', 'BL-SHOW-001')
                ->where('documents.0.documentData.shipper.name', 'PT Sumber Makmur')
            );
    }

    public function test_show_page_exposes_document_data_for_all_five_types_and_legacy_records(): void
    {
        $asg = 'ASG-ALL5-' . uniqid();
        $payloads = [
            1 => [
                'documentDetail' => ['number' => 'BL-001', 'date' => '2026-12-01'],
                'shipper' => ['name' => 'Shipper A', 'address' => 'Addr A', 'taxId' => '111'],
                'consignee' => ['name' => 'Consignee A', 'address' => 'Addr B', 'taxId' => '222'],
                'notifyParty' => ['name' => 'Notify A', 'address' => 'Addr C', 'taxId' => '333'],
                'transportDetail' => ['portOfLoading' => 'POL', 'portOfDischarge' => 'POD', 'shippName' => 'MV Star', 'voyage' => 'V1'],
                'cargoDetail' => [['descriptionOfGoods' => 'Excavator', 'hsCodePol' => '8429.52.00', 'grossWeight' => '1000', 'packages' => '1', 'volume' => '10']],
                'quantity' => ['totalGrossWeight' => '1000', 'totalGrossWeightUnit' => 'kg', 'totalPackages' => '1', 'totalPackagesUnit' => 'Unit', 'totalVolume' => '10', 'totalVolumeUnit' => 'm³'],
            ],
            2 => [
                'documentDetail' => ['number' => 'CI-001', 'date' => '2026-12-01', 'shipmentContractNumber' => 'SC-1', 'termOfShipment' => 'FOB', 'oceanFreightCurrency' => 'USD', 'oceanFreight' => '500', 'insuranceCurrency' => 'USD', 'insurance' => '100'],
                'shipper' => ['name' => 'Shipper A'],
                'consignee' => ['name' => 'Consignee A'],
                'cargoDetail' => [['descriptionOfGoods' => 'Excavator', 'quantityOfPackage' => '1', 'packageUnitMeasurement' => 'Unit', 'quantityOfGoods' => '1', 'goodsUnitMeasurement' => 'Unit', 'currency' => 'USD', 'priceOfGoods' => '50000']],
                'totalQuantity' => ['totalPackages' => '1', 'totalPackagesUnit' => 'Unit', 'totalGoods' => '1', 'totalGoodsUnit' => 'Unit', 'totalPrice' => '50000', 'totalPriceCurrency' => 'USD'],
            ],
            3 => [
                'documentDetail' => ['number' => 'PL-001', 'date' => '2026-12-01', 'shipmentContractNumber' => 'SC-1', 'termOfShipment' => 'FOB'],
                'cargoDetail' => [[
                    'descriptionOfGoods' => 'Excavator',
                    'quantityOfPackage' => '1',
                    'packageUnitMeasurement' => 'Unit',
                    'goodsQuantities' => [
                        ['id' => 'm1', 'measurementType' => 'gross_weight', 'measurementDescription' => 'Gross Weight', 'quantityOfGoods' => '1000', 'goodsUnitMeasurement' => 'KGS'],
                    ],
                ]],
            ],
            4 => [
                'documentDetail' => ['number' => 'COO-001', 'date' => '2026-12-01'],
                'commercialInvoiceRef' => ['number' => 'CI-001', 'date' => '2026-12-01'],
                'cargoDetail' => [['descriptionOfGoods' => 'Excavator', 'quantityOfPackage' => '1', 'packageUnitMeasurement' => 'Unit', 'hsCodePol' => '8429.52.00', 'netWeight' => '900', 'grossWeight' => '1000', 'volume' => '10']],
            ],
            5 => [
                'documentDetail' => ['number' => 'INS-001', 'date' => '2026-12-01'],
                'documentReference' => ['commercialInvoiceNumber' => 'CI-001', 'billOfLadingNumber' => 'BL-001', 'shipmentContractNumber' => 'SC-1'],
                'cargoDetail' => [['descriptionOfGoods' => 'Excavator', 'hsCodePol' => '8429.52.00']],
                'quantity' => ['totalGrossWeight' => '1000', 'totalGrossWeightUnit' => 'kg', 'totalPackages' => '1', 'totalPackagesUnit' => 'Unit', 'totalVolume' => '10', 'totalVolumeUnit' => 'm³'],
                'insurance' => ['amountInsured' => '55000'],
            ],
        ];

        $createdIds = [];
        foreach ($payloads as $typeId => $data) {
            $doc = Document::create([
                'assignment_no_ref' => $asg,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $typeId,
                'document_data'     => $data,
                'file_name'         => "doc_{$typeId}.pdf",
                'file_path'         => "documents/{$asg}/doc_{$typeId}.pdf",
                'status'            => DocumentStatus::PENDING,
                'uploaded_by'       => $this->customerUser->id,
            ]);
            $createdIds[$typeId] = (string) $doc->id;
        }

        $response = $this->actingAs($this->supervisorUser)->get("/verifikasi-berkas/{$asg}");
        $response->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VerifikasiBerkas/Show', false)
                ->has('documents', 5)
                ->where('documents', function ($docs) use ($createdIds, $payloads) {
                    foreach ($payloads as $typeId => $expected) {
                        $found = collect($docs)->firstWhere('id', $createdIds[$typeId]);
                        if (!$found) return false;
                        if (($found['documentData']['documentDetail']['number'] ?? null) !== $expected['documentDetail']['number']) {
                            return false;
                        }
                    }
                    return true;
                })
            );

        $legacyAsg = 'TRK-LEGACY-' . uniqid();
        Document::create([
            'assignment_no_ref' => $legacyAsg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeINV->id,
            'document_data'     => [
                'title'              => 'Legacy CI',
                'shipper'            => 'Legacy Shipper',
                'total_amount'       => 'USD 10,000',
                'document_number'    => 'INV-LEGACY-1',
                'shipment_reference' => $legacyAsg,
            ],
            'file_name'         => 'legacy.pdf',
            'file_path'         => "documents/{$legacyAsg}/legacy.pdf",
            'status'            => DocumentStatus::VERIFIED,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $this->actingAs($this->supervisorUser)
            ->get("/verifikasi-berkas/{$legacyAsg}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('VerifikasiBerkas/Show', false)
                ->has('documents', 1)
                ->where('documents.0.documentNumber', 'INV-LEGACY-1')
                ->where('documents.0.documentData.total_amount', 'USD 10,000')
            );
    }

    public function test_supervisor_can_verify_document(): void
    {
        $asg = 'ASG-' . uniqid();

        $doc = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => [
                'documentDetail' => ['number' => 'BL-VERIFY-001'],
            ],
            'file_name'         => 'bl_verify.pdf',
            'file_path'         => 'documents/' . $asg . '/bl_verify.pdf',
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)
            ->post("/verifikasi-berkas/{$doc->id}/verify", [
                'notes' => 'All stamps and seals valid.',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success', 'Document bl_verify.pdf successfully verified.');

        $doc->refresh();
        $this->assertEquals(DocumentStatus::VERIFIED, $doc->status);
        $this->assertEquals($this->supervisorUser->id, $doc->verified_by);
        $this->assertNotNull($doc->verified_at);
        $this->assertEquals('All stamps and seals valid.', $doc->remarks);
    }

    public function test_supervisor_can_reject_document_with_reason(): void
    {
        $asg = 'ASG-' . uniqid();

        $doc = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => [
                'documentDetail' => ['number' => 'BL-REJECT-001'],
            ],
            'file_name'         => 'bl_reject.pdf',
            'file_path'         => 'documents/' . $asg . '/bl_reject.pdf',
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)
            ->post("/verifikasi-berkas/{$doc->id}/reject", [
                'notes' => 'Signature missing on page 2.',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('error', 'Document bl_reject.pdf rejected.');

        $doc->refresh();
        $this->assertEquals(DocumentStatus::REJECTED, $doc->status);
        $this->assertEquals($this->supervisorUser->id, $doc->verified_by);
        $this->assertEquals('Signature missing on page 2.', $doc->remarks);
    }

    public function test_rejection_requires_notes(): void
    {
        $asg = 'ASG-' . uniqid();

        $doc = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => ['documentDetail' => ['number' => 'BL-TEST']],
            'file_name'         => 'bl_test.pdf',
            'file_path'         => 'documents/' . $asg . '/bl_test.pdf',
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)
            ->post("/verifikasi-berkas/{$doc->id}/reject", [
                'notes' => '',
            ]);

        $response->assertSessionHasErrors('notes');
        $doc->refresh();
        $this->assertEquals(DocumentStatus::PENDING, $doc->status);
    }

    public function test_supervisor_can_preview_uploaded_pdf(): void
    {
        Storage::fake('public');

        $asg = 'ASG-' . uniqid();
        $file = UploadedFile::fake()->create('contract.pdf', 100, 'application/pdf');
        $path = $file->storeAs("documents/{$asg}", 'contract.pdf', 'public');

        $doc = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => ['documentDetail' => ['number' => 'BL-PDF-001']],
            'file_name'         => 'contract.pdf',
            'file_path'         => $path,
            'status'            => DocumentStatus::PENDING,
            'uploaded_by'       => $this->customerUser->id,
        ]);

        $response = $this->actingAs($this->supervisorUser)->get("/verifikasi-berkas/file/{$doc->id}");

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
    }
    public function test_revision_resubmission_keeps_verified_documents_intact(): void
    {
        $asg = 'ASG-' . uniqid();

        // 1. Doc BL is already VERIFIED
        $docBL = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeBL->id,
            'document_data'     => ['documentDetail' => ['number' => 'BL-001', 'date' => '2026-08-28']],
            'file_name'         => 'bl.pdf',
            'file_path'         => "documents/{$asg}/bl.pdf",
            'status'            => DocumentStatus::VERIFIED,
            'uploaded_by'       => $this->customerUser->id,
            'verified_by'       => $this->supervisorUser->id,
            'verified_at'       => now(),
            'remarks'           => 'Verified ok',
        ]);

        // 2. Doc INV was REJECTED with note
        $docINV = Document::create([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => $this->docTypeINV->id,
            'document_data'     => ['documentDetail' => ['number' => 'INV-001', 'date' => '2026-08-28']],
            'file_name'         => 'inv.pdf',
            'file_path'         => "documents/{$asg}/inv.pdf",
            'status'            => DocumentStatus::REJECTED,
            'uploaded_by'       => $this->customerUser->id,
            'verified_by'       => $this->supervisorUser->id,
            'remarks'           => 'Typo in total price',
        ]);

        // 3-5. Create docs 3, 4, 5 as VERIFIED
        for ($i = 3; $i <= 5; $i++) {
            Document::create([
                'assignment_no_ref' => $asg,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $i,
                'document_data'     => ['documentDetail' => ['number' => "DOC-00{$i}"]],
                'file_name'         => "doc_{$i}.pdf",
                'file_path'         => "documents/{$asg}/doc_{$i}.pdf",
                'status'            => DocumentStatus::VERIFIED,
                'uploaded_by'       => $this->customerUser->id,
                'verified_by'       => $this->supervisorUser->id,
                'verified_at'       => now(),
            ]);
        }

        // Customer revises doc INV via saveStep
        $service = app(\App\Services\DocumentSubmissionService::class);
        $service->saveStep([
            'assignment_no_ref' => $asg,
            'customer_id'       => $this->customer->id,
            'document_type_id'  => 2,
            'document_data'     => ['documentDetail' => ['number' => 'INV-001-FIXED', 'date' => '2026-08-28']],
            'file_name'         => 'inv_fixed.pdf',
            'file_path'         => "documents/{$asg}/inv_fixed.pdf",
        ], $this->customerUser->id);

        $docINV->refresh();
        $this->assertEquals(DocumentStatus::DRAFT, $docINV->status);
        $this->assertNull($docINV->remarks);

        // Customer finalizes resubmission
        $service->submitFinal($asg);

        $docBL->refresh();
        $docINV->refresh();

        // BL must REMAIN VERIFIED
        $this->assertEquals(DocumentStatus::VERIFIED, $docBL->status);

        // INV must be PENDING (ready for re-review)
        $this->assertEquals(DocumentStatus::PENDING, $docINV->status);
        $this->assertNull($docINV->remarks);
    }

    public function test_verification_still_succeeds_and_creates_session_when_notification_dispatch_fails(): void
    {
        $asg = 'ASG-REDIS-DOWN-' . uniqid();

        $docTypes = \App\Models\DocumentType::all();
        $lastDoc = null;
        foreach ($docTypes as $index => $dt) {
            $isLast = ($index === $docTypes->count() - 1);
            $doc = Document::create([
                'assignment_no_ref' => $asg,
                'customer_id'       => $this->customer->id,
                'document_type_id'  => $dt->id,
                'document_data'     => [
                    'documentDetail' => ['number' => 'DOC-' . $dt->id],
                    'cargoDetail'    => [
                        ['descriptionOfGoods' => 'Excavator CAT 320', 'quantityOfGoods' => 2, 'goodsUnitMeasurement' => 'UNIT'],
                    ],
                    'totalQuantity'  => ['totalGoods' => 2, 'totalGoodsUnit' => 'UNIT'],
                ],
                'file_name'         => "doc_{$dt->id}.pdf",
                'file_path'         => "documents/{$asg}/doc_{$dt->id}.pdf",
                'status'            => $isLast ? DocumentStatus::PENDING : DocumentStatus::VERIFIED,
                'uploaded_by'       => $this->customerUser->id,
                'verified_by'       => $isLast ? null : $this->supervisorUser->id,
                'verified_at'       => $isLast ? null : now(),
            ]);
            if ($isLast) {
                $lastDoc = $doc;
            }
        }

        // Simulate queue/Redis failure when SessionCreated is dispatched
        \Illuminate\Support\Facades\Event::listen(\App\Events\ShippingSession\SessionCreated::class, function () {
            throw new \RuntimeException('Simulated Redis connection refused');
        });

        $response = $this->actingAs($this->supervisorUser)
            ->post("/verifikasi-berkas/{$lastDoc->id}/verify", [
                'notes' => 'Verified despite notification queue outage.',
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $this->assertDatabaseHas('shipping_sessions', [
            'assignment_no' => $asg,
            'customer_id'   => $this->customer->id,
        ]);
    }
}

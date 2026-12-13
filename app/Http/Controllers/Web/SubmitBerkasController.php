<?php

namespace App\Http\Controllers\Web;

use App\Enums\DocumentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveDocumentStepRequest;
use App\Models\Customer;
use App\Models\Document;
use App\Services\DocumentSubmissionService;
use App\Services\InternalNotificationService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SubmitBerkasController extends Controller
{
    public function __construct(
        private DocumentSubmissionService $documentSubmissionService
    ) {}

    /**
     * Tampilkan halaman wizard SubmitBerkas beserta daftar customer.
     */
    public function index(): Response
    {
        return Inertia::render('SubmitBerkas/SubmitBerkas', [
            'customers' => Customer::latest()->get(),
            'assignments' => $this->documentSubmissionService->getAssignmentSummaries(),
        ]);
    }

    /**
     * Simpan customer baru dari AddCustomerModal.
     */
    public function storeCustomer(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'required|string|min:3|max:255',
            'pic_name'     => 'required|string|min:2|max:255',
            'phone'        => ['required', 'string', 'min:10', 'max:15', 'regex:/^[0-9+\-\s()]+$/'],
            'email'        => 'required|email|max:255',
            'address'      => 'required|string|min:5|max:500',
        ], [
            'company_name.required' => 'Nama perusahaan wajib diisi.',
            'company_name.min'      => 'Nama perusahaan minimal 3 karakter.',
            'pic_name.required'     => 'Nama PIC wajib diisi.',
            'phone.required'        => 'Nomor telepon wajib diisi.',
            'phone.min'             => 'Nomor telepon minimal 10 karakter.',
            'phone.max'             => 'Nomor telepon maksimal 15 karakter.',
            'phone.regex'           => 'Nomor telepon hanya boleh berisi angka.',
            'email.required'        => 'Email perusahaan wajib diisi.',
            'email.email'           => 'Format email tidak valid.',
            'address.required'      => 'Alamat lengkap wajib diisi.',
            'address.min'           => 'Alamat lengkap minimal 5 karakter.',
        ]);

        $customer = Customer::create($validated);

        return response()->json([
            'message'  => 'Customer added successfully',
            'customer' => $customer,
        ], 201);
    }

    /**
     * Generate assignment_no_ref baru.
     */
    public function startAssignment(Request $request)
    {
        $ref = $this->documentSubmissionService->generateAssignmentRef();
        return response()->json([
            'assignment_no_ref' => $ref,
        ]);
    }

    /**
     * Simpan satu dokumen per-step.
     */
    public function saveStep(SaveDocumentStepRequest $request)
    {
        $data = $request->validated();

        // Simpan file fisik jika diunggah langsung
        if ($request->hasFile('pdf')) {
            $file = $request->file('pdf');
            $path = $file->store('pdf_dokumen/' . $data['assignment_no_ref'], 'public');
            
            $data['file_name'] = $file->getClientOriginalName();
            $data['file_path'] = $path;
        }

        $document = $this->documentSubmissionService->saveStep(
            $data,
            auth()->id()
        );

        return response()->json($document);
    }

    /**
     * Ambil seluruh dokumen dalam satu assignment.
     */
    public function show(string $assignmentNoRef)
    {
        $documents = $this->documentSubmissionService->getByAssignmentRef($assignmentNoRef);

        return response()->json($documents);
    }

    /**
     * Finalisasi submission di Preview PIB.
     */
   public function finalize(string $assignmentNoRef)
    {
        $this->documentSubmissionService->submitFinal($assignmentNoRef);

        // Internal notification: submitFinal() uses a mass update that
        // bypasses Eloquent observers, so notify verifiers explicitly.
        $pendingCount = Document::query()
            ->where('assignment_no_ref', $assignmentNoRef)
            ->where('status', DocumentStatus::PENDING->value)
            ->count();
        app(InternalNotificationService::class)->notifyDocumentSubmitted($assignmentNoRef, $pendingCount);

        return redirect()
            ->route('submit-berkas.index')
            ->with('success', "Seluruh berkas assignment {$assignmentNoRef} berhasil disimpan.");
    }

    /**
     * Halaman status hasil submission.
     */
    public function status(string $assignmentNoRef): Response
    {
        $documents = $this->documentSubmissionService->getByAssignmentRef($assignmentNoRef);

        return Inertia::render('SubmitBerkas/Status', [
            'assignmentNoRef' => $assignmentNoRef,
            'documents'       => $documents,
        ]);
    }
}

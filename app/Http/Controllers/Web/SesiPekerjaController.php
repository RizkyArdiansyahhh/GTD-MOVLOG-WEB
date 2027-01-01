<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\MovementStatus;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\SyncStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Services\Notifications\SessionNotificationDispatcher;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
use App\Models\SessionCheckpoint;
use App\Models\SessionCheckpointPic;
use App\Models\SessionUnit;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\MovementService;
use App\Services\PackingListProgressService;
use App\Services\SessionCheckpointService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sesi Pekerja Controller (Web / Inertia)
 *
 * Used by Super Admin to manage heavy equipment work sessions, monitor checkpoints,
 * manage physical movement identities (Tongkang/Truck), and inspect isolated per-movement reports.
 */
class SesiPekerjaController extends Controller
{
    public function __construct(
        private readonly SessionCheckpointService $sessionCheckpointService,
        private readonly MovementService $movementService,
    ) {}

    /**
     * GET /sesi-pekerja
     * Display the heavy equipment work sessions management page for Super Admin.
     */
    public function index(Request $request): Response
    {
        $this->authorizeSuperAdmin($request);

        $fieldWorkers = $this->getActiveFieldWorkers();
        $masterCheckpoints = $this->getMasterCheckpoints();

        $sessions = ShippingSession::with([
            'customer:id,company_name',
            'sessionCheckpoints.checkpoint',
            'sessionCheckpoints.picUser',
            'sessionCheckpoints.pics.user',
            'currentCheckpoint',
        ])
            ->withCount('units')
            ->latest()
            ->get()
            ->map(function (ShippingSession $session) use ($masterCheckpoints) {
                $stages = $this->buildLightweightStagesForIndex($session, $masterCheckpoints);

                $activeStage = collect($stages)->firstWhere('status', 'aktif');
                $isDelivered = ($session->status === ShippingSessionStatus::DELIVERED);

                $currentStageName = $isDelivered
                    ? 'Site'
                    : ($activeStage['stage_name'] ?? 'Kapal');

                $petugas = $isDelivered
                    ? (collect($stages)->last()['pic_user']['name'] ?? '-')
                    : ($activeStage['pic_user']['name'] ?? '-');

                $unitSummary = !empty($session->cargo_name)
                    ? (string) $session->cargo_name
                    : '-';

                return [
                    'id'           => (string) $session->id,
                    'sessionId'    => $session->assignment_no ?? (string) $session->id,
                    'customerName' => $session->customer?->company_name,
                    'origin'       => $session->origin,
                    'destination'  => $session->destination,
                    'unitName'     => $unitSummary,
                    'unitsCount'   => (int) ($session->units_count ?? 0),
                    'currentStage' => $currentStageName,
                    'status'       => $session->status->value,
                    'isDelivered'  => $isDelivered,
                    'petugas'      => $petugas,
                    'createdAt'    => $session->created_at?->format('Y-m-d H:i'),
                    'stages'       => $stages,
                    'notes'        => $session->notes,
                ];
            });

        return Inertia::render('KelolaSesi/Index', [
            'fieldWorkers' => $fieldWorkers,
            'sessions'     => $sessions,
        ]);
    }

    /**
     * GET /sesi-pekerja/{session}
     * Display session detail with checkpoint progression stepper and physical movements.
     */
    public function show(Request $request, string $session): Response
    {
        $this->authorizeSessionViewer($request);

        $fieldWorkers = $this->getActiveFieldWorkers();
        $canEditAllocation = $this->canManageMovementAllocation($request->user());

        $sessionModel = ShippingSession::with([
            'customer:id,company_name',
            'sessionCheckpoints.checkpoint',
            'sessionCheckpoints.picUser',
            'sessionCheckpoints.pics.user',
            'currentCheckpoint',
            'units',
        ])
            ->where('id', $session)
            ->orWhere('assignment_no', $session)
            ->first();

        if (!$sessionModel) {
            return Inertia::render('KelolaSesi/Show', [
                'session'      => null,
                'requestedId'  => $session,
                'fieldWorkers' => $fieldWorkers,
            ]);
        }

        $masterCheckpoints = $this->getMasterCheckpoints();
        $stages = $this->buildFullStagesForSession($sessionModel, $masterCheckpoints);

        $unitsList = $sessionModel->units->isNotEmpty()
            ? $sessionModel->units->map(fn (SessionUnit $u) => [
                'id'        => (string) $u->id,
                'unit_name' => $u->unit_name,
                'quantity'  => (int) $u->quantity,
                'notes'     => $u->notes,
            ])->values()->toArray()
            : [
                [
                    'id'        => (string) $sessionModel->id,
                    'unit_name' => $sessionModel->cargo_name ?? '-',
                    'quantity'  => (int) $sessionModel->total_quantity,
                    'notes'     => null,
                ],
            ];

        return Inertia::render('KelolaSesi/Show', [
            'session' => [
                'id'                   => (string) $sessionModel->id,
                'sessionId'            => $sessionModel->assignment_no ?? (string) $sessionModel->id,
                'status'               => $sessionModel->status->value,
                'customerName'         => $sessionModel->customer?->company_name,
                'origin'               => $sessionModel->origin,
                'destination'          => $sessionModel->destination,
                'cargoName'            => $sessionModel->cargo_name,
                'totalQuantity'        => (float) $sessionModel->total_quantity,
                'cargoUnit'            => $sessionModel->unit ?? 'Unit',
                'notes'                => $sessionModel->notes,
                'createdAt'            => $sessionModel->created_at?->format('Y-m-d H:i'),
                'units'                => $unitsList,
                'stages'               => $stages,
                'finance_triggered_at' => $sessionModel->finance_triggered_at?->toISOString(),
                'finance_notes'        => $sessionModel->finance_notes,
            ],
            'requestedId'       => $session,
            'fieldWorkers'      => $fieldWorkers,
            'canEditAllocation' => $canEditAllocation,
        ]);
    }

    /**
     * PATCH /sesi-pekerja/{session}/movements/{movement}/allocation
     * Admin or Supervisor updates a movement's allocated quantity/unit via Web.
     * Allowed even after the movement has reports or quantity logs (workers are locked on mobile).
     */
    public function updateMovementAllocation(
        Request $request,
        ShippingSession $session,
        Movement $movement,
    ): RedirectResponse|JsonResponse {
        if (!$this->canManageMovementAllocation($request->user())) {
            abort(403, 'Hanya Admin atau Supervisor yang dapat mengubah alokasi armada melalui Web.');
        }

        $movement->loadMissing('sessionCheckpoint');
        abort_unless(
            $movement->sessionCheckpoint && $movement->sessionCheckpoint->shipping_session_id === $session->id,
            404,
            'Armada tidak ditemukan pada sesi pengiriman ini.'
        );

        $validated = $request->validate([
            'allocated_quantity' => ['nullable', 'numeric', 'min:0'],
            'allocated_unit'     => ['nullable', 'string', 'max:50'],
        ]);

        $movement->update([
            'allocated_quantity' => array_key_exists('allocated_quantity', $validated) && $validated['allocated_quantity'] !== null
                ? (float) $validated['allocated_quantity']
                : null,
            'allocated_unit'     => $validated['allocated_unit'] ?? $movement->allocated_unit,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Alokasi armada berhasil diperbarui.',
                'data'    => [
                    'id'                 => $movement->id,
                    'movement_name'      => $movement->movement_name,
                    'allocated_quantity' => $movement->allocated_quantity !== null ? (float) $movement->allocated_quantity : null,
                    'allocated_unit'     => $movement->allocated_unit,
                ],
            ]);
        }

        return redirect()
            ->back()
            ->with('success', 'Alokasi armada berhasil diperbarui.');
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/assign
     * Assign PIC to a session checkpoint.
     */
    public function assignStage(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
    ): RedirectResponse {
        $this->authorizeSuperAdmin($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        $validated = $request->validate([
            'pic_user_id' => [
                'nullable',
                'string',
                Rule::exists('users', 'id'),
            ],
            'worker_ids' => ['nullable', 'array'],
        ]);

        try {
            $beforePicIds = SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                ->pluck('user_id')
                ->when(!empty($stage->pic_user_id), fn ($col) => $col->push($stage->pic_user_id))
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->values()
                ->all();
            $afterPicIds = $beforePicIds;

            $workerIds = $request->input('worker_ids');
            if (is_array($workerIds) && !empty($workerIds)) {
                $filteredIds = array_values(array_filter(array_map('strval', $workerIds)));
                if (!empty($filteredIds)) {
                    $primaryId = $filteredIds[0];
                    $this->sessionCheckpointService->assignCheckpoint($stage, $primaryId, 'ALL', true);
                    foreach (array_slice($filteredIds, 1) as $wId) {
                        $this->sessionCheckpointService->assignCheckpoint($stage, $wId, 'ALL', false);
                    }
                    SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                        ->whereNotIn('user_id', $filteredIds)
                        ->delete();
                    $afterPicIds = array_values(array_unique($filteredIds));
                }
            } elseif (!empty($validated['pic_user_id'])) {
                $this->sessionCheckpointService->assignCheckpoint(
                    $stage,
                    $validated['pic_user_id'],
                    'ALL',
                    true,
                );
                SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                    ->where('user_id', '!=', $validated['pic_user_id'])
                    ->delete();
                $afterPicIds = [(string) $validated['pic_user_id']];
            }

            $addedPicIds = array_values(array_diff($afterPicIds, $beforePicIds));
            $removedPicIds = array_values(array_diff($beforePicIds, $afterPicIds));
            if (!empty($addedPicIds) || !empty($removedPicIds)) {
                $addedStagesByUser = [];
                foreach ($addedPicIds as $addedId) {
                    $addedStagesByUser[$addedId] = [(string) $stage->id];
                }
                $removedStagesByUser = [];
                foreach ($removedPicIds as $removedId) {
                    $removedStagesByUser[$removedId] = [(string) $stage->id];
                }
                app(SessionNotificationDispatcher::class)->dispatchAssigned(
                    $session,
                    (string) Str::ulid(),
                    $addedPicIds,
                    $removedPicIds,
                    $request->user()?->id !== null ? (string) $request->user()->id : null,
                    $removedStagesByUser,
                    $addedStagesByUser,
                );
            }
        } catch (BusinessException $e) {
            return redirect()->back()->withErrors(['stage' => $e->getMessage()]);
        }

        $stage->loadMissing('checkpoint');
        $stageName = $stage->checkpoint?->name ?? 'Checkpoint';

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Assignment ' . $stageName . ' berhasil disimpan.');
    }

    /**
     * POST /sesi-pekerja/{session}/assign-all
     * Batch assign PIC for all session checkpoints at once.
     */
    public function assignAllStages(
        Request $request,
        ShippingSession $session,
    ): RedirectResponse {
        $this->authorizeSuperAdmin($request);

        $validated = $request->validate([
            'assignments' => ['required', 'array'],
        ]);

        $batchAddedPicIds = [];
        $batchRemovedPicIds = [];
        $batchAddedStagesByUser = [];
        $batchRemovedStagesByUser = [];

        foreach ($validated['assignments'] as $stageId => $picData) {
            if (empty($picData)) {
                continue;
            }
            $stage = $session->sessionCheckpoints()->find($stageId);
            if ($stage && $stage->status !== SessionCheckpointStatus::COMPLETED) {
                try {
                    $beforePicIds = SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                        ->pluck('user_id')
                        ->when(!empty($stage->pic_user_id), fn ($col) => $col->push($stage->pic_user_id))
                        ->map(fn ($id) => (string) $id)
                        ->unique()
                        ->values()
                        ->all();
                    $afterPicIds = $beforePicIds;

                    if (is_array($picData)) {
                        $workerIds = array_values(array_filter(array_map('strval', $picData)));
                        if (!empty($workerIds)) {
                            $primaryId = $workerIds[0];
                            $this->sessionCheckpointService->assignCheckpoint($stage, $primaryId, 'ALL', true);
                            foreach (array_slice($workerIds, 1) as $workerId) {
                                $this->sessionCheckpointService->assignCheckpoint($stage, $workerId, 'ALL', false);
                            }
                            SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                                ->whereNotIn('user_id', $workerIds)
                                ->delete();
                            $afterPicIds = array_values(array_unique($workerIds));
                        }
                    } elseif (is_string($picData)) {
                        $this->sessionCheckpointService->assignCheckpoint($stage, $picData, 'ALL', true);
                        SessionCheckpointPic::where('session_checkpoint_id', $stage->id)
                            ->where('user_id', '!=', $picData)
                            ->delete();
                        $afterPicIds = [(string) $picData];
                    }

                    $stageAddedIds = array_values(array_diff($afterPicIds, $beforePicIds));
                    $stageRemovedIds = array_values(array_diff($beforePicIds, $afterPicIds));
                    $batchAddedPicIds = array_merge($batchAddedPicIds, $stageAddedIds);
                    $batchRemovedPicIds = array_merge($batchRemovedPicIds, $stageRemovedIds);
                    foreach ($stageAddedIds as $addedId) {
                        $batchAddedStagesByUser[$addedId][] = (string) $stage->id;
                    }
                    foreach ($stageRemovedIds as $removedId) {
                        $batchRemovedStagesByUser[$removedId][] = (string) $stage->id;
                    }
                } catch (BusinessException $e) {
                    // Ignore stage that cannot be updated
                }
            }
        }

        $batchAddedPicIds = array_values(array_unique($batchAddedPicIds));
        $batchRemovedPicIds = array_values(array_unique($batchRemovedPicIds));
        foreach ($batchAddedStagesByUser as $userId => $stageIds) {
            $batchAddedStagesByUser[$userId] = array_values(array_unique($stageIds));
        }
        foreach ($batchRemovedStagesByUser as $userId => $stageIds) {
            $batchRemovedStagesByUser[$userId] = array_values(array_unique($stageIds));
        }
        if (!empty($batchAddedPicIds) || !empty($batchRemovedPicIds)) {
            app(SessionNotificationDispatcher::class)->dispatchAssigned(
                $session,
                (string) Str::ulid(),
                $batchAddedPicIds,
                $batchRemovedPicIds,
                $request->user()?->id !== null ? (string) $request->user()->id : null,
                $batchRemovedStagesByUser,
                $batchAddedStagesByUser,
            );
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Penugasan seluruh petugas PIC berhasil disimpan.');
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/complete
     * Mark an active session checkpoint as complete.
     */
    public function completeStage(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
    ): RedirectResponse {
        $this->authorizeSuperAdmin($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        try {
            $this->sessionCheckpointService->completeCheckpoint(
                $stage,
                $request->user(),
                $request->boolean('force_complete', false),
                is_string($request->input('reason')) ? $request->input('reason') : null
            );
        } catch (BusinessException $e) {
            return redirect()->back()->withErrors(['stage' => $e->getMessage()]);
        }

        $stage->loadMissing('checkpoint');
        $stageName = $stage->checkpoint?->name ?? 'Checkpoint';

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Tahap ' . $stageName . ' berhasil diselesaikan.');
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/movements
     * Register a new physical movement (Step 1 Tongkang or Step 3 Truck).
     */
    public function storeMovement(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
    ): RedirectResponse {
        $this->authorizeSuperAdmin($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        $validated = $request->validate([
            'movement_name'      => ['nullable', 'string', 'max:255'],
            'barge_id'           => ['nullable', 'integer'],
            'truck_id'           => ['nullable', 'integer'],
            'parent_movement_id' => ['nullable', 'string'],
            'allocated_quantity' => ['nullable', 'numeric', 'min:0'],
        ]);

        try {
            $this->movementService->createMovement(
                $session,
                $stage,
                $validated,
                $request->user()->id
            );
        } catch (BusinessException $e) {
            return redirect()->back()->withErrors(['movement' => $e->getMessage()]);
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Armada fisik berhasil didaftarkan.');
    }

    /**
     * DELETE /sesi-pekerja/{session}/movements/{movement}
     * Delete an unstarted movement.
     */
    public function deleteMovement(
        Request $request,
        ShippingSession $session,
        Movement $movement,
    ): RedirectResponse {
        $this->authorizeSuperAdmin($request);

        try {
            $this->movementService->deleteMovement($session, $movement);
        } catch (BusinessException $e) {
            return redirect()->back()->withErrors(['movement' => $e->getMessage()]);
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Armada berhasil dihapus.');
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/movements/{movement}/reports
     * Save isolated movement-specific report form values and uploaded photos.
     */
    public function saveReport(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
        Movement $movement,
    ): RedirectResponse|JsonResponse {
        $this->authorizeSuperAdminOnly($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        $validated = $request->validate([
            'base_version'              => ['nullable', 'integer', 'min:1'],
            'fields'                    => ['nullable', 'array'],
            'delivery_note_date'        => ['nullable', 'date_format:Y-m-d'],
            'fields.delivery_note_date' => ['nullable', 'date_format:Y-m-d'],
            'latitude'                  => ['nullable', 'numeric'],
            'longitude'                 => ['nullable', 'numeric'],
            'event_at'                  => ['nullable', 'date'],
            'photos'                    => ['nullable', 'array'],
            'photos.*'                  => ['nullable'],
            'photos.*.*'                => ['nullable', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ]);

        $fieldValues = $validated['fields'] ?? [];
        if (array_key_exists('delivery_note_date', $validated) && !array_key_exists('delivery_note_date', $fieldValues)) {
            $fieldValues['delivery_note_date'] = $validated['delivery_note_date'];
        }
        $baseVersion = isset($validated['base_version']) ? (int) $validated['base_version'] : null;
        $photosData = [];

        // Handle direct file uploads keyed by field_key (single file or array of files)
        if ($request->hasFile('photos')) {
            foreach ($request->file('photos') as $fieldKey => $uploadedItem) {
                $files = is_array($uploadedItem) ? $uploadedItem : [$uploadedItem];
                foreach ($files as $idx => $uploadedFile) {
                    if ($uploadedFile && $uploadedFile->isValid()) {
                        $path = $uploadedFile->store('reports/photos', 'public');
                        $photosData[] = [
                            'field_key'  => (string) $fieldKey,
                            'photo_url'  => Storage::disk('public')->url($path),
                            'taken_at'   => Carbon::now(),
                            'sort_order' => (int) $idx,
                        ];
                    }
                }
            }
        }

        try {
            $report = $this->movementService->saveMovementReportData(
                $session,
                $stage,
                $movement,
                $fieldValues,
                $photosData,
                $request->user()->id,
                isset($validated['latitude']) ? (float) $validated['latitude'] : null,
                isset($validated['longitude']) ? (float) $validated['longitude'] : null,
                !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
                baseVersion: $baseVersion,
            );
        } catch (BusinessException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success'    => false,
                    'message'    => $e->getMessage(),
                    'error_code' => $e->getErrorCode() ?: 'BUSINESS_RULE_VIOLATION',
                ], 422);
            }
            return redirect()->back()->withErrors(['report' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Laporan armada berhasil disimpan.',
                'data'    => [
                    'id'      => $report->id,
                    'version' => $report->version,
                ],
            ]);
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Laporan armada berhasil disimpan.');
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/movements/{movement}/complete-report
     * Mark an isolated movement report as COMPLETED.
     */
    public function completeReport(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
        Movement $movement,
    ): RedirectResponse|JsonResponse {
        $this->authorizeSuperAdminOnly($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        $validated = $request->validate([
            'base_version' => ['nullable', 'integer', 'min:1'],
        ]);

        $baseVersion = isset($validated['base_version']) ? (int) $validated['base_version'] : null;

        try {
            $report = $this->movementService->completeMovementReport(
                $session,
                $stage,
                $movement,
                userId: (string) $request->user()->id,
                baseVersion: $baseVersion
            );
        } catch (BusinessException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success'    => false,
                    'message'    => $e->getMessage(),
                    'error_code' => $e->getErrorCode() ?: 'BUSINESS_RULE_VIOLATION',
                ], 422);
            }
            return redirect()->back()->withErrors(['report' => $e->getMessage()]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Laporan armada '{$movement->movement_name}' berhasil diselesaikan.",
                'data'    => [
                    'id'      => $report->id,
                    'version' => $report->version,
                    'status'  => $report->status->value,
                ],
            ]);
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', "Laporan armada '{$movement->movement_name}' berhasil diselesaikan.");
    }

    /**
     * POST /sesi-pekerja/{session}/stages/{stage}/movements/{movement}/discharge-progress
     * Record repeated discharge progress for a movement.
     */
    public function storeDischargeProgress(
        Request $request,
        ShippingSession $session,
        SessionCheckpoint $stage,
        Movement $movement,
    ): RedirectResponse {
        $this->authorizeSuperAdminOnly($request);

        abort_unless(
            $stage->shipping_session_id === $session->id,
            404,
            'Checkpoint tidak ditemukan untuk sesi ini.'
        );

        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'notes'    => ['nullable', 'string', 'max:500'],
            'event_at' => ['nullable', 'date'],
        ]);

        try {
            $this->movementService->recordDischargeProgress(
                $session,
                $stage,
                $movement,
                (float) $validated['quantity'],
                !empty($validated['event_at']) ? Carbon::parse($validated['event_at']) : null,
                $validated['notes'] ?? null,
                $request->user()->id,
                null
            );
        } catch (BusinessException $e) {
            return redirect()->back()->withErrors(['discharge' => $e->getMessage()]);
        }

        return redirect()
            ->route('sesi-pekerja.show', $session)
            ->with('success', 'Pencatatan progres pembongkaran muatan berhasil disimpan.');
    }

    /**
     * Lightweight stage projection for /sesi-pekerja index table (zero extra queries per session).
     * Avoids loading movements, reports, photos, discharge logs, and packing list progress.
     */
    private function buildLightweightStagesForIndex(ShippingSession $session, $masterCheckpoints): array
    {
        $existingByCheckpoint = $session->sessionCheckpoints->keyBy('checkpoint_id');
        $stageTypes = ['kapal', 'tongkang', 'pelabuhan', 'site'];
        $stageLabels = ['Kapal', 'Tongkang', 'Pelabuhan', 'Site'];

        return $masterCheckpoints->map(function ($checkpoint, $index) use (
            $existingByCheckpoint,
            $stageTypes,
            $stageLabels,
        ) {
            /** @var SessionCheckpoint|null $sc */
            $sc = $existingByCheckpoint->get($checkpoint->id);

            $statusStr = $sc
                ? match ($sc->status) {
                    SessionCheckpointStatus::COMPLETED   => 'selesai',
                    SessionCheckpointStatus::IN_PROGRESS => 'aktif',
                    default                              => 'pending',
                }
                : ($index === 0 ? 'aktif' : 'pending');

            $workersList = [];
            if ($sc && $sc->relationLoaded('pics')) {
                foreach ($sc->pics->sortByDesc('is_primary') as $picRecord) {
                    if ($picRecord->user) {
                        $workersList[] = [
                            'id'         => (string) $picRecord->user->id,
                            'name'       => $picRecord->user->name,
                            'is_primary' => (bool) $picRecord->is_primary,
                        ];
                    }
                }
            }
            if (empty($workersList) && $sc?->picUser) {
                $workersList[] = [
                    'id'         => (string) $sc->picUser->id,
                    'name'       => $sc->picUser->name,
                    'is_primary' => true,
                ];
            }

            $picUser = $sc?->picUser
                ? [
                    'id'    => (string) $sc->picUser->id,
                    'name'  => $sc->picUser->name,
                    'email' => $sc->picUser->email,
                ]
                : (!empty($workersList) ? [
                    'id'    => $workersList[0]['id'],
                    'name'  => $workersList[0]['name'],
                    'email' => null,
                ] : null);

            return [
                'id'          => $sc ? (string) $sc->id : (string) $checkpoint->id,
                'stage_type'  => $stageTypes[$index] ?? 'kapal',
                'stage_name'  => $stageLabels[$index] ?? ($checkpoint->name ?? 'Tahap ' . ($index + 1)),
                'stage_order' => (int) ($checkpoint->sequence ?? ($index + 1)),
                'status'      => $statusStr,
                'pic_user'    => $picUser,
                'workers'     => $workersList,
            ];
        })->values()->toArray();
    }

    /**
     * Build the full array of 4 sequential stages (Kapal, Tongkang, Pelabuhan, Site)
     * including resolved physical movements and isolated report instances.
     */
    private function buildFullStagesForSession(ShippingSession $session, $masterCheckpoints): array
    {
        $existingSessionCheckpoints = $session->sessionCheckpoints->keyBy('checkpoint_id');

        $stageTypes = ['kapal', 'tongkang', 'pelabuhan', 'site'];
        $stageLabels = ['Kapal', 'Tongkang', 'Pelabuhan', 'Site'];

        // Parent tongkangs available for Step 3
        $step1Checkpoint = $session->sessionCheckpoints->first(fn ($sc) => $sc->checkpoint?->sequence === 1);
        $availableParentTongkangs = $step1Checkpoint
            ? Movement::where('session_checkpoint_id', $step1Checkpoint->id)->get()->map(fn ($m) => [
                'id'            => (string) $m->id,
                'movement_name' => $m->movement_name,
            ])->toArray()
            : [];

        // Runtime packing list item options from session units
        $packingListOptions = $session->units->isNotEmpty()
            ? $session->units->map(fn ($u) => $u->unit_name . ($u->quantity > 1 ? " ({$u->quantity}x)" : ''))->toArray()
            : (!empty($session->cargo_name) ? [$session->cargo_name] : []);

        return $masterCheckpoints->map(function ($checkpoint, $index) use (
            $session,
            $existingSessionCheckpoints,
            $stageTypes,
            $stageLabels,
            $availableParentTongkangs,
            $packingListOptions
        ) {
            /** @var SessionCheckpoint|null $sc */
            $sc = $existingSessionCheckpoints->get($checkpoint->id);

            if (!$sc) {
                $anyActive = $session->sessionCheckpoints->where('status', SessionCheckpointStatus::IN_PROGRESS)->count() > 0;
                $defaultStatus = ($index === 0 && !$anyActive) ? SessionCheckpointStatus::IN_PROGRESS : SessionCheckpointStatus::PENDING;

                $sc = SessionCheckpoint::create([
                    'shipping_session_id' => $session->id,
                    'checkpoint_id'       => $checkpoint->id,
                    'status'              => $defaultStatus,
                    'sync_status'         => SyncStatus::SYNCED,
                ]);
                $sc->load('checkpoint', 'picUser');
            }

            $statusStr = match ($sc->status) {
                SessionCheckpointStatus::COMPLETED   => 'selesai',
                SessionCheckpointStatus::IN_PROGRESS => 'aktif',
                default                              => 'pending',
            };

            $stageType = $stageTypes[$index] ?? 'kapal';
            $stageName = $stageLabels[$index] ?? ($checkpoint->name ?? 'Tahap ' . ($index + 1));
            $sequence = (int) ($checkpoint->sequence ?? ($index + 1));

            // Resolve physical movements for this stage using MovementService
            try {
                $rawMovements = $this->movementService->resolveMovementsForCheckpoint($session, $sc);
            } catch (\Throwable) {
                $rawMovements = collect();
            }

            $movementsList = $rawMovements->map(function (Movement $mov) use ($session, $sc) {
                try {
                    $report = $this->movementService->getReportForMovement($session, $sc, $mov);
                } catch (\Throwable) {
                    $report = null;
                }

                $reportValuesMap = [];
                if ($report) {
                    foreach ($report->reportValues as $rv) {
                        $key = $rv->templateField?->field_key ?? (string) $rv->template_field_id;
                        $rawVal = $rv->value;
                        if (is_string($rawVal) && (str_starts_with($rawVal, '{') || str_starts_with($rawVal, '['))) {
                            $decoded = json_decode($rawVal, true);
                            $reportValuesMap[$key] = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $rawVal;
                        } else {
                            $reportValuesMap[$key] = $rawVal;
                        }
                    }
                }

                if ($report && !isset($reportValuesMap['delivery_note_date']) && $report->delivery_note_date !== null) {
                    $reportValuesMap['delivery_note_date'] = $report->delivery_note_date->format('Y-m-d');
                }

                $photosList = [];
                if ($report) {
                    foreach ($report->photos as $rp) {
                        $photosList[] = [
                            'id'                => (string) $rp->id,
                            'template_field_id' => $rp->template_field_id,
                            'field_key'         => $rp->field_key ?? $rp->templateField?->field_key,
                            'photo_url'         => $rp->photo_url,
                            'caption'           => $rp->caption,
                            'taken_at'          => $rp->taken_at?->format('Y-m-d H:i:s'),
                        ];
                    }
                }

                $reportStatusStr = $report?->status?->value ?? 'not_started';
                $isCompleted = ($report?->status === ReportStatus::COMPLETED);

                // Discharge progress logs & metrics for this movement
                try {
                    $dischargeLogsData = $this->movementService->getDischargeProgressLogs($session, $sc, $mov);
                } catch (\Throwable) {
                    $dischargeLogsData = ['logs' => [], 'total_quantity' => 0];
                }
                $dischargeLogs = array_map(fn ($log) => [
                    'id'        => (string) $log['id'],
                    'quantity'  => (float) $log['quantity'],
                    'event_at'  => $log['event_at'],
                    'notes'     => $log['notes'],
                    'user_name' => $log['created_by']['name'] ?? 'Petugas',
                ], $dischargeLogsData['logs']);

                $allocatedQty = (float) ($mov->allocated_quantity ?? 0);
                $reportedQty = (float) $dischargeLogsData['total_quantity'];
                $remainingQty = max(0.0, $allocatedQty - $reportedQty);
                $percentage = $allocatedQty > 0 ? round(($reportedQty / $allocatedQty) * 100, 2) : 0.0;

                return [
                    'id'                 => (string) $mov->id,
                    'movement_name'      => $mov->movement_name,
                    'movement_type'      => $mov->movement_type->value ?? 'transfer',
                    'parent_movement_id' => $mov->parent_movement_id ? (string) $mov->parent_movement_id : null,
                    'parent_name'        => $mov->parentMovement?->movement_name,
                    'sequence'           => (int) $mov->sequence,
                    'status'             => $mov->status->value,
                    'report_status'      => $reportStatusStr,
                    'is_completed'       => $isCompleted,
                    'allocated_quantity' => $allocatedQty,
                    'reported_quantity'  => $reportedQty,
                    'remaining_quantity' => $remainingQty,
                    'percentage'         => $percentage,
                    'discharge_logs'     => $dischargeLogs,
                    'report'             => $report ? [
                        'id'          => (string) $report->id,
                        'status'      => $report->status->value,
                        'version'     => (int) $report->version,
                        'event_at'           => $report->event_at?->format('Y-m-d H:i:s'),
                        'delivery_note_date' => $report->delivery_note_date?->format('Y-m-d'),
                        'latitude'           => $report->latitude ? (float) $report->latitude : null,
                        'longitude'   => $report->longitude ? (float) $report->longitude : null,
                        'values'      => $reportValuesMap,
                        'photos'      => $photosList,
                    ] : null,
                ];
            })->values()->toArray();

            $completedCount = collect($movementsList)->where('is_completed', true)->count();
            $totalCount = count($movementsList);

            // Inject runtime packing list item options into snapshot fields if present
            $snapshot = $sc->template_snapshot;
            if ($snapshot && isset($snapshot['fields']) && is_array($snapshot['fields'])) {
                foreach ($snapshot['fields'] as &$field) {
                    if (($field['field_key'] ?? '') === 'packing_list_item' && empty($field['options'])) {
                        $field['options'] = $packingListOptions;
                    }
                }
            }

            $workersList = [];
            if ($sc->relationLoaded('pics') || $sc->pics()->exists()) {
                $picsCollection = $sc->pics->sortByDesc('is_primary');
                foreach ($picsCollection as $picRecord) {
                    if ($picRecord->user) {
                        $workersList[] = [
                            'id'                   => (string) $picRecord->user->id,
                            'name'                 => $picRecord->user->name,
                            'email'                => $picRecord->user->email,
                            'phone'                => $picRecord->user->phone,
                            'employee_id'          => $picRecord->user->phone ? 'ID: ' . $picRecord->user->phone : null,
                            'is_primary'           => (bool) $picRecord->is_primary,
                            'responsibility_scope' => $picRecord->responsibility_scope ?? 'ALL',
                        ];
                    }
                }
            }
            if (empty($workersList) && $sc->picUser) {
                $workersList[] = [
                    'id'                   => (string) $sc->picUser->id,
                    'name'                 => $sc->picUser->name,
                    'email'                => $sc->picUser->email,
                    'phone'                => $sc->picUser->phone,
                    'employee_id'          => $sc->picUser->phone ? 'ID: ' . $sc->picUser->phone : null,
                    'is_primary'           => true,
                    'responsibility_scope' => 'ALL',
                ];
            }

            $packingListProgress = app(PackingListProgressService::class)->getCheckpointProgress($session, $sc);

            return [
                'id'                       => (string) $sc->id,
                'stage_type'               => $stageType,
                'stage_name'               => $stageName,
                'stage_order'              => $sequence,
                'status'                   => $statusStr,
                'can_add_movement'         => ($sequence === 1 || $sequence === 3),
                'movement_label'           => ($sequence === 1 || $sequence === 2) ? 'Tongkang / LCT' : 'Armada Truk',
                'completed_movement_count' => $completedCount,
                'total_movement_count'     => $totalCount,
                'is_ready_to_complete'     => ($totalCount > 0 && $completedCount === $totalCount),
                'template_snapshot'        => $snapshot,
                'available_parents'        => ($sequence === 3) ? $availableParentTongkangs : [],
                'movements'                => $movementsList,
                'packing_list_progress'    => $packingListProgress,
                'pic_user'                 => $sc->picUser ? [
                    'id'    => (string) $sc->picUser->id,
                    'name'  => $sc->picUser->name,
                    'email' => $sc->picUser->email,
                ] : (!empty($workersList) ? [
                    'id'    => $workersList[0]['id'],
                    'name'  => $workersList[0]['name'],
                    'email' => $workersList[0]['email'],
                ] : null),
                'workers'                  => $workersList,
                'notes'                    => null,
                'started_at'               => $sc->actual_start?->toISOString(),
                'completed_at'             => $sc->actual_finish?->toISOString(),
            ];
        })->values()->toArray();
    }

    /**
     * Authorize viewing session detail (Super Admin, Staff, or Supervisor).
     */
    private function authorizeSessionViewer(Request $request): void
    {
        $user = $request->user();

        $hasAccess = $user && (
            $user->hasRole(UserRole::SuperAdmin->value) ||
            $user->hasRole('super-admin') ||
            $user->hasRole('Super Admin') ||
            $user->hasRole('Super-Admin') ||
            $user->hasRole('staff') ||
            $user->hasRole('Staff') ||
            $user->hasRole('supervisor') ||
            $user->hasRole('Supervisor')
        );

        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses ke halaman Kelola Sesi Pekerja.');
        }
    }

    /**
     * Only Admin or Supervisor may adjust movement allocations on Web.
     */
    private function canManageMovementAllocation(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->hasRole(UserRole::SuperAdmin->value)
            || $user->hasRole('super-admin')
            || $user->hasRole('Super Admin')
            || $user->hasRole('Super-Admin')
            || $user->hasRole('supervisor')
            || $user->hasRole('Supervisor');
    }

    /**
     * Authorize that the current user has the Super Admin role.
     */
    private function authorizeSuperAdmin(Request $request): void
    {
        $user = $request->user();

        $hasAccess = $user && $user->hasAnyRole(UserRole::picAssignerRoles());

        if (!$hasAccess) {
            abort(403, 'Anda tidak memiliki akses ke halaman Kelola Sesi Pekerja.');
        }
    }

    /**
     * Authorize that the current user is strictly Super Admin (mutations restricted from staff).
     */
    private function authorizeSuperAdminOnly(Request $request): void
    {
        $user = $request->user();

        $isSuperAdmin = $user && (
            $user->hasRole(UserRole::SuperAdmin->value) ||
            $user->hasRole('super-admin') ||
            $user->hasRole('Super Admin') ||
            $user->hasRole('Super-Admin')
        );

        if (!$isSuperAdmin) {
            abort(403, 'Aksi ini hanya dapat dilakukan oleh Super Admin.');
        }
    }

    /**
     * Fetch active users with the role 'field-worker' from the database.
     */
    private function getActiveFieldWorkers()
    {
        $fieldWorkerRoles = [
            UserRole::FieldWorker->value,
            'field-worker',
            'Field Worker',
            'field_worker',
            'fieldworker',
        ];

        $workers = User::whereHas('roles', function ($query) use ($fieldWorkerRoles) {
            $query->whereIn('name', $fieldWorkerRoles)
                  ->orWhereRaw('LOWER(name) IN (?, ?, ?, ?)', ['field-worker', 'field worker', 'field_worker', 'fieldworker']);
        })->get();

        if ($workers->isEmpty()) {
            $workers = User::where(function ($q) {
                $q->whereRaw('LOWER(email) LIKE ?', ['%fieldworker%'])
                  ->orWhereRaw('LOWER(name) LIKE ?', ['%field worker%'])
                  ->orWhereRaw('LOWER(email) LIKE ?', ['%worker%']);
            })->get();
        }

        return $workers->filter(function ($worker) {
            $statusVal = is_object($worker->status) ? $worker->status->value : (string) $worker->status;
            return strtolower($statusVal) !== 'inactive' && strtolower($statusVal) !== 'tidak aktif';
        })
        ->values()
        ->map(function ($worker) {
            return [
                'id'           => (string) $worker->id,
                'name'         => $worker->name,
                'email'        => $worker->email,
                'phone'        => $worker->phone,
                'employee_id'  => $worker->phone ? 'ID: ' . $worker->phone : null,
                'role_label'   => 'Field Worker',
                'status_label' => 'Active',
            ];
        });
    }

    /**
     * Ensure the 4 sequential master checkpoints exist and return them ordered by sequence.
     */
    private function getMasterCheckpoints()
    {
        $checkpoints = Checkpoint::orderBy('sequence', 'asc')->get();

        if ($checkpoints->isEmpty()) {
            $defaults = [
                ['name' => 'Kapal', 'sequence' => 1, 'description' => 'Proses pengiriman menggunakan Kapal Utama'],
                ['name' => 'Tongkang', 'sequence' => 2, 'description' => 'Transfer kargo melalui Tongkang ke muara'],
                ['name' => 'Pelabuhan', 'sequence' => 3, 'description' => 'Bongkar muat dan inspeksi di Pelabuhan Semayang'],
                ['name' => 'Site', 'sequence' => 4, 'description' => 'Tiba di lokasi site tambang / proyek tujuan akhir'],
            ];

            foreach ($defaults as $cp) {
                Checkpoint::firstOrCreate(
                    ['name' => $cp['name']],
                    ['sequence' => $cp['sequence'], 'description' => $cp['description']]
                );
            }

            $checkpoints = Checkpoint::orderBy('sequence', 'asc')->get();
        }

        return $checkpoints;
    }

    /**
     * Get a default customer ID for session creation.
     */
    private function getDefaultCustomerId(): string
    {
        $customer = Customer::first();

        if (!$customer) {
            $customer = Customer::create([
                'company_name' => 'Default Customer',
            ]);
        }

        return (string) $customer->id;
    }
}
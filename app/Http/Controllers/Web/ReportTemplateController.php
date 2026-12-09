<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Checkpoint;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Services\ReportTemplateService;
use App\Services\SessionCheckpointService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ReportTemplateController (Read-Only SOP Catalog)
 *
 * Master report templates are strictly defined as Schema-as-Code (ReportTemplateSeeder)
 * because their field keys, scopes, gate rules, and master-data bindings are tightly
 * coupled to backend domain tables (CIQP, Lashings, Berths, Storage, Drivers) and
 * the Flutter field-worker application screens.
 */
class ReportTemplateController extends Controller
{
    public function __construct(
        protected ReportTemplateService $reportTemplateService
    ) {}

    /**
     * Display the read-only catalog of master SOP report templates across the 4 stages.
     */
    public function index(Request $request): Response
    {
        $this->authorizeSuperAdmin($request);

        $templates = $this->reportTemplateService->listTemplates()->map(function (ReportTemplate $template) {
            $snapshot = SessionCheckpointService::buildTemplateSnapshotForTemplate($template);
            $activeFields = $snapshot['fields'] ?? [];
            $activePhotos = $snapshot['photo_slots'] ?? [];
            $activeActions = $snapshot['actions'] ?? [];

            $isUsedInReports = Report::where('report_template_id', $template->id)->exists();
            $isUsedInSnapshots = SessionCheckpoint::whereRaw(
                "template_snapshot->>'template_id' = ?",
                [(string) $template->id]
            )->exists();

            return [
                'id'                     => $template->id,
                'name'                   => $template->name,
                'description'            => $template->description,
                'checkpoint_id'          => $template->checkpoint_id,
                'checkpoint_name'        => $template->checkpoint?->name,
                'checkpoint_sequence'    => $template->checkpoint?->sequence,
                'applies_to_report_type' => $template->applies_to_report_type?->value ?? 'movement',
                'actions_count'          => count($activeActions),
                'fields_count'           => count($activeFields),
                'photo_slots_count'      => count($activePhotos),
                'total_fields_count'     => count($activeFields) + count($activePhotos),
                'is_used'                => ($isUsedInReports || $isUsedInSnapshots),
                'is_locked'              => true,
                'actions'                => $activeActions,
                'fields'                 => $activeFields,
                'photo_slots'            => $activePhotos,
                'created_at'             => $template->created_at?->format('Y-m-d H:i'),
                'updated_at'             => $template->updated_at?->format('Y-m-d H:i'),
            ];
        });

        $checkpoints = Checkpoint::orderBy('sequence', 'asc')
            ->get(['id', 'name', 'sequence']);

        return Inertia::render('TemplateLaporan/Index', [
            'templates'   => $templates,
            'checkpoints' => $checkpoints,
        ]);
    }

    /**
     * Authorize that the current user has the Super Admin role.
     */
    private function authorizeSuperAdmin(Request $request): void
    {
        $user = $request->user();

        $hasSuperAdminRole = $user && (
            $user->hasRole(UserRole::SuperAdmin->value) ||
            $user->hasRole('super-admin') ||
            $user->hasRole('Super Admin') ||
            $user->hasRole('Super-Admin')
        );

        if (!$hasSuperAdminRole) {
            abort(403, 'Hanya Super Admin yang berhak melihat standar template laporan.');
        }
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\WorkflowTemplate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    private function authorizeManager(): void
    {
        if (! Auth::user()?->canManageProjects()) {
            throw new AuthorizationException('Only admin, PM or business developer can manage projects.');
        }
    }

    /**
     * Project list is admin/PM/BD-oversight territory plus the accountant
     * (who needs the project picker on /payments-page). Engineers and
     * freelancers see projects only via the views they're already gated
     * for — keep the JSON endpoint behind the same wall.
     */
    private function authorizeReader(): void
    {
        $u = Auth::user();
        if (! $u?->hasRole('admin', 'pm', 'business developer', 'accountant')) {
            throw new AuthorizationException('Only admin, PM, business developer or accountant can list projects.');
        }
    }

    public function index(): JsonResponse
    {
        $this->authorizeReader();
        return response()->json(
            Project::with(['client', 'workflow'])->latest()->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'client_id'      => ['required', 'exists:clients,id'],
            'name'           => ['required', 'string', 'max:255'],
            'description'    => ['nullable', 'string'],
            'status'         => ['sometimes', Rule::in(['in_progress', 'issues', 'done', 'declined', 'hold'])],
            'sign_date'      => ['nullable', 'date'],
            'start_date'     => ['nullable', 'date'],
            'lod'            => ['sometimes', Rule::in(['200', '300', '400'])],
            'area'           => ['sometimes', 'integer', function ($attribute, $value, $fail) {
                // -1 is the documented "area doesn't apply" sentinel for
                // consultancy / advisory projects. Anything else must be a
                // positive square-meter figure.
                if ((int) $value !== -1 && (int) $value < 1) {
                    $fail('Area must be at least 1 m² (or -1 to mark as not applicable).');
                }
            }],
            'priority'       => ['sometimes', Rule::in(['standard', 'priority', 'critical'])],
            'address'        => ['nullable', 'string', 'max:255'],
            // Contract value drives Phase 7 — Won Contract — 33/66/100 TSRs
            // auto-create payment rows at apply-template time. Without it,
            // those tasks materialise as normal Finance tasks and the
            // accountant types the amount manually.
            'contract_value' => ['nullable', 'numeric', 'min:0'],
            'currency'       => ['nullable', 'string', 'size:3'],
            // Template is required at project creation now: blank-workflow
            // projects historically landed in a half-set-up "hold" state
            // with no tasks. Force callers to commit to a template up
            // front so the project lands with a workable workflow on day 1.
            'template_id'    => ['required', 'exists:workflow_templates,id'],
        ]);

        $templateId       = $data['template_id'];
        $requestedStatus  = $data['status'] ?? null;
        unset($data['template_id']);

        // Wrap project creation + template application together. If
        // applyToProject throws partway (bad TSR ref, etc.), we don't want
        // an orphaned project row with no workflow — that's exactly the
        // half-set-up state the "template required" rule above was trying
        // to prevent.
        $project = DB::transaction(function () use ($data, $templateId) {
            $project  = Project::create($data);
            $template = WorkflowTemplate::findOrFail($templateId);
            $template->applyToProject($project);
            return $project;
        });

        $project->refresh();

        // The Project::saving state-machine snaps in_progress/done/issues
        // to `hold` when no workflow exists yet — surface that as a
        // user-visible note instead of silently overriding the form.
        $notes = [];
        if ($requestedStatus
            && $requestedStatus !== $project->status
            && in_array($requestedStatus, ['in_progress', 'done', 'issues'], true)) {
            $notes[] = "Status set to \"{$project->status}\" — a project can't be \"{$requestedStatus}\" until it has a workflow with tasks. "
                     . ($project->workflow ? 'Start the workflow to flip it to in_progress.' : 'Apply a template or add tasks first.');
        }

        return response()->json([
            ...$project->load(['client', 'workflow.tasks'])->toArray(),
            'notes' => $notes,
        ], 201);
    }

    public function show(Project $project): JsonResponse
    {
        $this->authorizeReader();
        return response()->json(
            $project->load(['client', 'workflow.tasks'])
        );
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'           => ['sometimes', 'string', 'max:255'],
            'description'    => ['nullable', 'string'],
            'status'         => ['sometimes', Rule::in(['in_progress', 'issues', 'done', 'declined', 'hold'])],
            'sign_date'      => ['nullable', 'date'],
            'start_date'     => ['nullable', 'date'],
            'lod'            => ['sometimes', Rule::in(['200', '300', '400'])],
            'area'           => ['sometimes', 'integer', function ($attribute, $value, $fail) {
                // -1 is the documented "area doesn't apply" sentinel for
                // consultancy / advisory projects. Anything else must be a
                // positive square-meter figure.
                if ((int) $value !== -1 && (int) $value < 1) {
                    $fail('Area must be at least 1 m² (or -1 to mark as not applicable).');
                }
            }],
            'priority'       => ['sometimes', Rule::in(['standard', 'priority', 'critical'])],
            'address'        => ['nullable', 'string', 'max:255'],
            'client_id'      => ['sometimes', 'exists:clients,id'],
            'contract_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency'       => ['sometimes', 'nullable', 'string', 'size:3'],
        ]);

        // Priority changes the *client-promised* hours stored on each task
        // (case × priority). LOD/area only change the *actual* hours applied
        // by TaskScheduler at Q-time, so they don't touch expected_hours —
        // but they do shift the schedule chain, so the cascade still runs.
        $changedKeys = array_keys($data);

        DB::transaction(function () use ($project, $data, $changedKeys) {
            $project->update($data);
            $project->recomputeAfterFactorChange($changedKeys);
        });

        return response()->json($project->fresh()->load(['client', 'workflow']));
    }

    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeManager();

        $project->delete();

        return response()->json(null, 204);
    }
}

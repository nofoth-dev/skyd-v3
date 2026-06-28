<?php

namespace App\Http\Controllers;

use App\Models\PaymentAdjustment;
use App\Models\Project;
use App\Models\WorkflowTemplate;
use App\Services\ProjectHoldService;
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
            throw new AuthorizationException('Only admin or PM can manage projects.');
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
            // `hold` is intentionally NOT creatable: a project is created with
            // a mandatory template whose workflow starts immediately (tasks go
            // live), and Workflow::saved would promote a just-created `hold`
            // project straight back to in_progress anyway. Holding is a
            // post-creation action (PATCH) that also locks the live tasks.
            'status'         => ['sometimes', Rule::in(['in_progress', 'waiting', 'done', 'declined'])],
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
        $project = DB::transaction(function () use ($data, $templateId, $requestedStatus) {
            $project  = Project::create($data);
            $template = WorkflowTemplate::findOrFail($templateId);
            $template->applyToProject($project);
            // applyToProject now starts the workflow ONLY if the project has a
            // start_date; otherwise the workflow stays pending with its tasks
            // locked. A project created with no workflow snaps to 'hold' — but a
            // workflow exists now, so restore the intended status. The workflow
            // (and its first task) opens later, the moment a start_date is set.
            $project->refresh();
            if ($project->status === 'hold' && $requestedStatus !== 'hold') {
                $project->update(['status' => $requestedStatus ?? 'in_progress']);
            }
            return $project;
        });

        $project->refresh();

        // The Project::saving state-machine snaps in_progress/waiting/done
        // to `hold` when no workflow exists yet — surface that as a
        // user-visible note instead of silently overriding the form.
        $notes = [];
        if ($requestedStatus
            && $requestedStatus !== $project->status
            && in_array($requestedStatus, ['in_progress', 'waiting', 'done'], true)) {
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

        $wasHold = $project->status === 'hold';

        $data = $request->validate([
            'name'           => ['sometimes', 'string', 'max:255'],
            'description'    => ['nullable', 'string'],
            'status'         => ['sometimes', Rule::in(['in_progress', 'waiting', 'done', 'declined', 'hold'])],
            // Pausing a project requires a reason and a deadline so admin/PM
            // know why it stopped and when to revisit it. Required only when
            // the incoming status is `hold`.
            'hold_reason'    => ['nullable', 'string', 'max:1000', 'required_if:status,hold'],
            'hold_until'     => ['nullable', 'date', 'after:today', 'required_if:status,hold'],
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

        $newStatus    = $data['status'] ?? $project->status;
        // A *deliberate* hold action means status=hold is explicitly in the
        // payload — that covers entering hold and re-holding with a new date.
        // We key off the explicit payload value, NOT the defaulted $newStatus,
        // so editing an unrelated field on an already-held project doesn't
        // count as a hold action.
        $holdAction   = ($data['status'] ?? null) === 'hold';
        $enteringHold = $holdAction && ! $wasHold;
        $leavingHold  = $wasHold && array_key_exists('status', $data) && $newStatus !== 'hold';
        // Re-activating the frozen rows only makes sense when the project resumes
        // into a *live* status. Resuming straight into a terminal status
        // (done/declined) must NOT re-open the locked tasks — that would leave a
        // closed project with live work. In that case we only clear the hold
        // metadata below and let the rows stay locked / settle normally.
        $resumingActive = $leavingHold && in_array($newStatus, ['in_progress', 'waiting'], true);

        if ($holdAction) {
            // Reset the "expired hold already announced" flag whenever a fresh
            // hold deadline is set, so the daily command pings again when this
            // new window lapses. Only on a deliberate hold — not on every save
            // to an already-held project (that would re-trigger the alert).
            $data['hold_notified_at'] = null;
        } else {
            // Hold metadata only ever belongs on a held project. Strip any
            // stray hold_reason/hold_until from a non-hold save so they can't
            // linger on an active project (the leavingHold branch nulls the
            // persisted values separately).
            unset($data['hold_reason'], $data['hold_until']);
        }

        DB::transaction(function () use ($project, $data, $changedKeys, $enteringHold, $leavingHold, $resumingActive) {
            $project->update($data);

            $hold = app(ProjectHoldService::class);
            if ($enteringHold) {
                // Freeze the project's live tasks (state preserved for resume).
                $hold->lockTasks($project);
            } elseif ($leavingHold) {
                // Resume: wipe the hold metadata regardless of target status.
                // Only re-activate the frozen rows when resuming into a live
                // status — for a terminal resume (done/declined) we leave the
                // rows locked so the closed project doesn't sprout live work.
                if ($resumingActive) {
                    $hold->restoreTasks($project);
                }
                $project->update([
                    'hold_reason'      => null,
                    'hold_until'       => null,
                    'hold_notified_at' => null,
                ]);
                // A project can pick a start_date WHILE held — the Project::updated
                // hook refuses to start the workflow under a hold, so on resume a
                // still-pending workflow with a start_date needs starting now.
                // Otherwise it sits pending with its first task locked forever.
                // Only relevant when resuming into a live status.
                if ($resumingActive && $project->start_date) {
                    $project->workflow()->where('status', 'pending')->first()?->start();
                }
            }

            $project->recomputeAfterFactorChange($changedKeys);
        });

        return response()->json($project->fresh()->load(['client', 'workflow']));
    }

    public function destroy(Project $project): JsonResponse
    {
        $this->authorizeManager();

        // Deleting a project cascades payments → payment_adjustments (both
        // cascadeOnDelete), which would permanently destroy received money
        // receipts and the append-only adjustment trail. Refuse the delete when
        // the project carries any real money history.
        $hasReceived = $project->payments()->whereNotNull('received_at')->exists();
        $hasAdjustments = PaymentAdjustment::whereIn(
            'payment_id',
            $project->payments()->select('id')
        )->exists();

        if ($hasReceived || $hasAdjustments) {
            return response()->json([
                'message' => 'Cannot delete this project: it has received payments or payment adjustments. Money history must be preserved.',
            ], 422);
        }

        $project->delete();

        return response()->json(null, 204);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\WorkflowTemplate;
use App\Models\WorkflowTemplateTask;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class WorkflowTemplateController extends Controller
{
    /**
     * Only admin/PM can mutate templates. Anyone else gets a 403 — they can
     * still read the catalog (used by the blade view to render previews).
     */
    private function authorizeManager(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            throw new AuthorizationException('Only admin/PM can manage workflow templates.');
        }
    }

    public function index(): JsonResponse
    {
        // Read open to any authenticated user — engineers see the dropdown
        // when starting a project, accountant references it on payments.
        if (! Auth::check()) {
            throw new AuthorizationException('Auth required.');
        }
        return response()->json(
            WorkflowTemplate::with('tasks.tsr')->orderBy('name')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255', 'unique:workflow_templates,name'],
            'description' => ['nullable', 'string'],
            'is_active'   => ['sometimes', 'boolean'],
        ]);

        return response()->json(WorkflowTemplate::create($data), 201);
    }

    public function show(WorkflowTemplate $template): JsonResponse
    {
        if (! Auth::check()) {
            throw new AuthorizationException('Auth required.');
        }
        return response()->json($template->load('tasks.tsr'));
    }

    public function update(Request $request, WorkflowTemplate $template): JsonResponse
    {
        $this->authorizeManager();
        $data = $request->validate([
            'name'        => ['sometimes', 'string', 'max:255', Rule::unique('workflow_templates','name')->ignore($template->id)],
            'description' => ['nullable', 'string'],
            'is_active'   => ['sometimes', 'boolean'],
        ]);

        $template->update($data);
        return response()->json($template);
    }

    public function destroy(WorkflowTemplate $template): JsonResponse
    {
        $this->authorizeManager();

        // Templates that are seeding live workflows can't be deleted without
        // breaking those projects' provenance trail (workflows.template_id
        // becomes a dangling FK). Force the user to deactivate the template
        // via the "Active — available to apply" toggle if they want to stop
        // future use; deletion is reserved for unused templates.
        $inUse = $template->workflows()->count();
        if ($inUse > 0) {
            return response()->json([
                'message' => "Can't delete this template — {$inUse} workflow(s) still reference it. Uncheck \"Active\" instead to stop offering it for new projects.",
                'in_use'  => $inUse,
            ], 422);
        }

        $template->delete();
        return response()->json(null, 204);
    }

    // Template task management

    public function storeTask(Request $request, WorkflowTemplate $template): JsonResponse
    {
        $this->authorizeManager();
        $data = $request->validate([
            'tsr_id'      => ['nullable', 'exists:tsrs,id'],
            'parent_id'   => ['nullable', 'exists:workflow_template_tasks,id'],
            'name'        => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'order'       => ['sometimes', 'integer', 'min:0'],
        ]);

        $data['template_id'] = $template->id;
        return response()->json(WorkflowTemplateTask::create($data), 201);
    }

    public function updateTask(Request $request, WorkflowTemplateTask $task): JsonResponse
    {
        $this->authorizeManager();
        $data = $request->validate([
            'tsr_id'      => ['nullable', 'exists:tsrs,id'],
            'name'        => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'order'       => ['sometimes', 'integer', 'min:0'],
        ]);

        $task->update($data);
        return response()->json($task);
    }

    public function destroyTask(WorkflowTemplateTask $task): JsonResponse
    {
        $this->authorizeManager();
        $task->delete();
        return response()->json(null, 204);
    }

    /**
     * Sync this template task's prerequisites — the other template tasks
     * that must finish before this one opens. Cleared edges are removed;
     * new ones are added. Validates against accidental self-loops and
     * cross-template references.
     */
    public function syncTaskPrerequisites(Request $request, WorkflowTemplateTask $task): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'prerequisites'   => ['required', 'array'],
            'prerequisites.*' => ['integer', 'exists:workflow_template_tasks,id'],
        ]);

        // Filter out the task itself and any task that belongs to a different template.
        $allowedIds = WorkflowTemplateTask::where('template_id', $task->template_id)
            ->where('id', '!=', $task->id)
            ->pluck('id')
            ->all();

        $clean = array_values(array_intersect(array_map('intval', $data['prerequisites']), $allowedIds));

        $task->prerequisites()->sync($clean);

        // Pivot mutations don't fire WorkflowTemplateTask::saved, so the
        // booted() cascade in the model would miss this edit. Trigger it
        // manually so the DAG rewiring lands on every live workflow that
        // was instantiated from the parent template.
        foreach ($task->template->workflows as $workflow) {
            $workflow->syncFromTemplate();
        }

        return response()->json($task->load('prerequisites:id,name'));
    }

    /**
     * Apply this template to a project — instantiates the workflow + clones every task.
     */
    public function applyToProject(Request $request, Project $project): JsonResponse
    {
        $this->authorizeManager();
        $data = $request->validate([
            'template_id' => ['required', 'exists:workflow_templates,id'],
        ]);

        $template = WorkflowTemplate::findOrFail($data['template_id']);

        try {
            $workflow = $template->applyToProject($project);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // A workflow exists now, so clear the no-workflow 'hold' snap (only a
        // workflow-less project is ever snapped to hold). The workflow itself
        // stays pending, locked, until the project gets a start_date.
        $project->refresh();
        if ($project->status === 'hold') {
            $project->update(['status' => 'in_progress']);
        }

        return response()->json($workflow->load('tasks'), 201);
    }
}

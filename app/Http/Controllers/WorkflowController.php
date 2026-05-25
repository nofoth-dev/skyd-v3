<?php

namespace App\Http\Controllers;

use App\Models\Workflow;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WorkflowController extends Controller
{
    private function authorizeManager(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            throw new AuthorizationException('Only admin or PM can manage workflows.');
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'project_id'  => ['nullable', 'exists:projects,id', 'required_without:tsr_id', 'unique:workflows,project_id'],
            'tsr_id'      => ['nullable', 'exists:tsrs,id', 'required_without:project_id'],
            'name'        => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ], [
            'project_id.unique' => 'This project already has a workflow. Each project flows through exactly one workflow.',
        ]);

        return response()->json(Workflow::create($data), 201);
    }

    public function show(Workflow $workflow): JsonResponse
    {
        if (! Auth::check()) {
            throw new AuthorizationException('Auth required.');
        }
        return response()->json(
            // workflow_tasks.parent_id was dropped — subtasks live in their
            // own table. Order by `order` only; parent_id no longer exists.
            $workflow->load(['tasks' => fn ($q) => $q->orderBy('order')])
        );
    }

    public function start(Workflow $workflow): JsonResponse
    {
        $this->authorizeManager();

        try {
            $workflow->start();
        } catch (\DomainException $e) {
            // Workflow::start refuses empty workflows, etc. Surface the
            // message to the user rather than swallowing it as a 500.
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($workflow->fresh()->load('tasks'));
    }

    public function update(Request $request, Workflow $workflow): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'        => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $workflow->update($data);

        return response()->json($workflow);
    }

    public function destroy(Workflow $workflow): JsonResponse
    {
        $this->authorizeManager();

        $workflow->delete();

        return response()->json(null, 204);
    }

    /**
     * Pull any new template tasks into this workflow (non-destructive).
     * Useful when admin adds a task to e.g. the Diamond template after
     * Diamond was already applied to existing projects.
     */
    public function syncTemplate(Workflow $workflow): JsonResponse
    {
        $this->authorizeManager();

        if (! $workflow->template_id) {
            return response()->json([
                'message' => 'This workflow was not created from a template, nothing to sync.',
            ], 422);
        }

        $report = $workflow->syncFromTemplate();

        return response()->json([
            'added_count'    => count($report['added']),
            'added'          => array_map(fn ($t) => ['id' => $t->id, 'name' => $t->name], $report['added']),
            'reordered'      => $report['reordered'],
            'edges_synced'   => $report['edges_synced'] ?? 0,
            'kept_custom'    => $report['kept_custom'],
        ]);
    }
}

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
        return response()->json(
            $workflow->load(['tasks' => fn ($q) => $q->orderBy('parent_id')->orderBy('order')])
        );
    }

    public function start(Workflow $workflow): JsonResponse
    {
        $this->authorizeManager();

        $workflow->start();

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
}

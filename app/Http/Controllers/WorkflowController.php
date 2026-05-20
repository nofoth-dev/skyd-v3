<?php

namespace App\Http\Controllers;

use App\Models\Workflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkflowController extends Controller
{
    public function store(Request $request): JsonResponse
    {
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
        $workflow->start();

        return response()->json($workflow->fresh()->load('tasks'));
    }

    public function update(Request $request, Workflow $workflow): JsonResponse
    {
        $data = $request->validate([
            'name'        => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);

        $workflow->update($data);

        return response()->json($workflow);
    }

    public function destroy(Workflow $workflow): JsonResponse
    {
        $workflow->delete();

        return response()->json(null, 204);
    }
}

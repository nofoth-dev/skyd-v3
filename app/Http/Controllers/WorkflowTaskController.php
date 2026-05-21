<?php

namespace App\Http\Controllers;

use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\TaskScheduler;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkflowTaskController extends Controller
{
    private function canManageWorkflow(): bool
    {
        return Auth::user()?->hasRole('admin', 'pm') ?? false;
    }

    public function store(Request $request, Workflow $workflow): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin or PM can add tasks to a workflow.');
        }

        $data = $request->validate([
            'name'          => ['required', 'string', 'max:255'],
            'description'   => ['nullable', 'string'],
            'position'      => ['nullable', 'string', 'max:32'],
            'order'         => ['sometimes', 'integer', 'min:0'],
            'assigned_to'   => ['nullable', 'exists:users,id'],
            'tsr_id'        => ['nullable', 'exists:tsrs,id'],
            'case'          => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            'assigned_date' => ['nullable', 'date'],
            'prerequisites' => ['sometimes', 'array'],
            'prerequisites.*' => ['exists:workflow_tasks,id'],
        ]);

        $prereqs = $data['prerequisites'] ?? [];
        unset($data['prerequisites']);
        $data['workflow_id'] = $workflow->id;

        // Subtasks materialize automatically from the TSR catalog via the
        // WorkflowTask::created model hook — nothing to do here.
        $task = WorkflowTask::create($data);

        if ($prereqs) {
            $task->prerequisites()->sync($prereqs);
        }

        return response()->json($task->load(['prerequisites', 'subtasks']), 201);
    }

    public function show(WorkflowTask $task): JsonResponse
    {
        return response()->json(
            $task->load(['subtasks', 'prerequisites', 'dependents', 'assignee'])
        );
    }

    public function update(Request $request, WorkflowTask $task): JsonResponse
    {
        $user = Auth::user();
        $isManager = $this->canManageWorkflow();
        $isAssignee = $user && (int) $task->assigned_to === (int) $user->id;

        // Engineers/assignees may only touch their own employee_status. Anything
        // that affects the workflow itself (case, hours, assignment, dates) is
        // admin/PM only.
        if (! $isManager) {
            if (! $isAssignee) {
                throw new AuthorizationException('Only the assigned engineer can update their task status.');
            }
            // Locked tasks haven't been opened by the workflow yet (prereqs not
            // done). Engineers can't start work on them — admin/PM must unblock
            // the chain first.
            if ($task->status === 'locked') {
                throw new AuthorizationException('This task is locked until its prerequisites are done.');
            }
            // Once an engineer has marked the task "done", they can't change it
            // back themselves — only an approved case-change request (edit /
            // redesign) re-opens the task. This prevents silent reopening of
            // completed work.
            if ($task->employee_status === 'done') {
                throw new AuthorizationException('Task is marked done. Request an edit or redesign to reopen it.');
            }
            $data = $request->validate([
                'employee_status' => ['required', Rule::in(['to_do', 'in_progress', 'done'])],
            ]);
            $task->update($data);

            return response()->json($task->fresh());
        }

        $data = $request->validate([
            'name'                   => ['sometimes', 'string', 'max:255'],
            'description'            => ['nullable', 'string'],
            'position'               => ['nullable', 'string', 'max:32'],
            'order'                  => ['sometimes', 'integer', 'min:0'],
            'assigned_to'            => ['nullable', 'exists:users,id'],
            'tsr_id'                 => ['nullable', 'exists:tsrs,id'],
            'case'                   => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            'assigned_date'          => ['nullable', 'date'],
            'expected_hours'         => ['nullable', 'numeric', 'min:0'],
            'employee_hours_factor'  => ['nullable', 'numeric', 'min:0'],
            'manual_override_finish' => ['nullable', 'date'],
            'employee_status'        => ['sometimes', Rule::in(['to_do', 'in_progress', 'done'])],
        ]);

        // Enforce TSR eligibility on the main task assignee too.
        $newAssignee = array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $task->assigned_to;
        $newTsrId    = array_key_exists('tsr_id', $data) ? $data['tsr_id'] : $task->tsr_id;
        if ($newAssignee && $newTsrId) {
            $tsr = Tsr::with('eligibleUsers:id,name')->find($newTsrId);
            if ($tsr) {
                $allowed = $tsr->eligibleUsers->pluck('id')->map(fn ($id) => (int) $id)->all();
                if (! empty($allowed) && ! in_array((int) $newAssignee, $allowed, true)) {
                    $names = $tsr->eligibleUsers->pluck('name')->implode(', ');
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'assigned_to' => "This TSR is only assignable to: {$names}. Update eligibility on the TSR catalog if you need someone else.",
                    ]);
                }
            }
        }

        $task->update($data);

        return response()->json($task->fresh());
    }

    public function start(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can change the workflow status.');
        }
        $task->start();

        return response()->json($task->fresh());
    }

    public function complete(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can change the workflow status.');
        }

        try {
            $task->complete();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($task->fresh()->load(['subtasks', 'dependents']));
    }

    public function syncPrerequisites(Request $request, WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin or PM can edit task dependencies.');
        }

        $data = $request->validate([
            'prerequisites'   => ['required', 'array'],
            'prerequisites.*' => ['exists:workflow_tasks,id'],
        ]);

        $task->prerequisites()->sync($data['prerequisites']);

        return response()->json($task->load('prerequisites'));
    }

    public function destroy(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin or PM can delete tasks.');
        }

        $task->delete();

        return response()->json(null, 204);
    }

    /**
     * Admin drag-and-drop reorder for an assignee's queue.
     *
     * Body: { assignee_id: int, task_ids: [int, …] } — the order of `task_ids`
     * is the new visual order. We persist that into `queue_order` (1..N) and
     * then run the scheduler over the whole queue so every Q (and downstream
     * S/T) reflects the new sequence.
     */
    public function reorder(Request $request): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can reorder the queue.');
        }

        $data = $request->validate([
            'assignee_id' => ['required', 'integer', 'exists:users,id'],
            'task_ids'    => ['required', 'array', 'min:1'],
            'task_ids.*'  => ['integer', 'exists:workflow_tasks,id'],
        ]);

        $assigneeId = (int) $data['assignee_id'];
        $taskIds    = array_values($data['task_ids']);

        // Every id in the list must actually belong to this assignee — guards
        // against an admin accidentally (or maliciously) moving someone else's
        // task into the wrong queue.
        $owned = WorkflowTask::whereIn('id', $taskIds)
            ->where('assigned_to', $assigneeId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($owned) !== count($taskIds)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'task_ids' => 'One or more tasks do not belong to this assignee.',
            ]);
        }

        DB::transaction(function () use ($taskIds) {
            // Use saveQuietly via raw update so we don't trip the scheduler
            // hooks N times — we recompute the whole queue once at the end.
            foreach ($taskIds as $i => $id) {
                WorkflowTask::where('id', $id)->update(['queue_order' => $i + 1]);
            }
        });

        app(TaskScheduler::class)->recomputeAssigneeQueue($assigneeId);

        return response()->json(['ok' => true, 'count' => count($taskIds)]);
    }
}

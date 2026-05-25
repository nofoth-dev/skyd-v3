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

    /**
     * Enforce TSR eligibility (tsr_user pivot) when both an assignee and a
     * TSR are present. Empty eligibility list = open to everyone.
     */
    private function assertAssigneeEligible(?int $assigneeId, ?int $tsrId): void
    {
        if (! $assigneeId || ! $tsrId) {
            return;
        }
        $tsr = Tsr::with('eligibleUsers:id,name')->find($tsrId);
        if (! $tsr) {
            return;
        }
        $allowed = $tsr->eligibleUsers->pluck('id')->map(fn ($id) => (int) $id)->all();
        if (! empty($allowed) && ! in_array((int) $assigneeId, $allowed, true)) {
            $names = $tsr->eligibleUsers->pluck('name')->implode(', ');
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_to' => "This TSR is only assignable to: {$names}. Update eligibility on the TSR catalog if you need someone else.",
            ]);
        }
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

        // Mirror update()'s eligibility guard at create time — otherwise an
        // admin can wire an ineligible assignee at creation, and only finds
        // out on the next edit.
        $this->assertAssigneeEligible(
            $data['assigned_to'] ?? null,
            $data['tsr_id'] ?? null
        );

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

        // Accountant closes the engineer-side of payment-tied tasks once
        // they've recorded the instalment on /payments-page. They behave
        // like the assignee for the employee_status flip: their part is
        // done. The phase/workflow status still requires admin/PM to mark
        // it done before the cascade opens the next task.
        $isAcctOnPaymentTask = ! $isManager
            && ! $isAssignee
            && $user?->canManagePayments()
            && $task->loadMissing('tsr')->isFinancialTask();

        // Engineers/assignees may only touch their own employee_status. Anything
        // that affects the workflow itself (case, hours, assignment, dates) is
        // admin/PM only.
        if (! $isManager) {
            if (! $isAssignee && ! $isAcctOnPaymentTask) {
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
        $this->assertAssigneeEligible($newAssignee, $newTsrId);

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
            'prerequisites.*' => ['exists:workflow_tasks,id', 'distinct'],
        ]);

        // Filter twice: only tasks in the same workflow (cross-workflow edges
        // would break the cascade), and never self-loop. Cycles are caught
        // before persisting so isReady() can't deadlock on an A→B→A graph.
        $allowedIds = WorkflowTask::where('workflow_id', $task->workflow_id)
            ->where('id', '!=', $task->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $clean = array_values(array_intersect(
            array_map('intval', $data['prerequisites']),
            $allowedIds
        ));

        if ($this->wouldCreateCycle($task, $clean)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'prerequisites' => 'These prerequisites would create a cycle in the workflow.',
            ]);
        }

        $task->prerequisites()->sync($clean);

        return response()->json($task->load('prerequisites'));
    }

    /**
     * Cycle check: walking forward from any proposed prereq, can we reach
     * the task we're about to attach them to? If yes, the edge closes a loop.
     */
    private function wouldCreateCycle(WorkflowTask $task, array $prereqIds): bool
    {
        if (empty($prereqIds)) {
            return false;
        }
        // BFS forward through dependents() starting from each prereq.
        $visited = [];
        $queue   = $prereqIds;
        while (! empty($queue)) {
            $current = array_shift($queue);
            if (isset($visited[$current])) continue;
            $visited[$current] = true;
            if ($current === $task->id) {
                return true;
            }
            $next = WorkflowTask::find($current)
                ?->dependents()
                ->pluck('workflow_tasks.id')
                ->all() ?? [];
            foreach ($next as $n) {
                if (! isset($visited[$n])) $queue[] = (int) $n;
            }
        }
        return false;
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

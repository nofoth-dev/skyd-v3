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

    /**
     * Workflow tasks are *engineering* work — limit assignees to roles that
     * actually do that work. Without this, an admin could accidentally drop
     * a task onto a business developer or accountant and the row would just
     * sit there forever because that user has no /sheet view to act on it.
     * Payment-method tasks are exempt: those are explicitly accountant work.
     */
    private function assertAssigneeRoleFits(?int $assigneeId, ?int $tsrId): void
    {
        if (! $assigneeId) {
            return;
        }
        $user = \App\Models\User::with('secondaryRoles')->find($assigneeId);
        if (! $user) return;

        // Finance / accounting tasks: the accountant is allowed and natural.
        $tsr = $tsrId ? Tsr::find($tsrId) : null;
        $isAccountantTask = $tsr && in_array(strtolower((string) $tsr->method), ['finance', 'accounting'], true);
        $allowed = $isAccountantTask
            ? ['engineer', 'freelancer', 'pm', 'admin', 'accountant']
            : ['engineer', 'freelancer', 'pm', 'admin'];

        if (! $user->hasRole(...$allowed)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_to' => "{$user->name} ({$user->role}) can't own a workflow task. Pick an engineer, freelancer or PM" . ($isAccountantTask ? ' (or accountant for finance/accounting tasks)' : '') . '.',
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
        $this->assertAssigneeRoleFits(
            $data['assigned_to'] ?? null,
            $data['tsr_id'] ?? null
        );

        // Subtasks materialize automatically from the TSR catalog via the
        // WorkflowTask::created model hook — nothing to do here.
        $task = WorkflowTask::create($data);

        if ($prereqs) {
            $task->prerequisites()->sync($prereqs);

            // The WorkflowTask::created hook ran openIfReady() before the DAG
            // edges existed — the sequential fallback may have wrongly opened
            // (and auto-started) this task, and openIfReady early-returns on
            // non-locked rows so the wrong-open is sticky. Mirror
            // Workflow::syncFromTemplate's relock dance: reset to locked, then
            // re-evaluate against the real prerequisites now in place.
            if (in_array($task->status, ['open', 'in_progress'], true)) {
                $task->status = 'locked';
                $task->started_at = null;
                $task->saveQuietly();
                // The premature open cascaded to any freshly-materialized
                // subtasks (openIfReady promotes a container's subtasks and
                // notifies their assignees). Re-lock those too so a held-back
                // phase doesn't leave its deliverables prematurely active.
                $task->subtasks()
                    ->whereIn('status', ['open', 'in_progress'])
                    ->update(['status' => 'locked', 'opened_at' => null, 'started_at' => null]);
                $task->refresh();
            }
            $task->openIfReady();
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
            // Coordination "data sent to client/third party" flag — manual,
            // admin/PM only (the engineer branch above can't reach here).
            'coordination_sent'      => ['sometimes', 'boolean'],
        ]);

        // A phase that owns subtasks isn't assigned to one engineer — the work
        // (and the assignment) lives on its subtasks.
        $newAssignee = array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $task->assigned_to;
        if ($newAssignee && $task->subtasks()->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'assigned_to' => 'This phase has subtasks — assign the subtasks instead, not the phase itself.',
            ]);
        }

        // Enforce TSR eligibility on the main task assignee too.
        $newTsrId = array_key_exists('tsr_id', $data) ? $data['tsr_id'] : $task->tsr_id;
        $this->assertAssigneeEligible($newAssignee, $newTsrId);
        $this->assertAssigneeRoleFits($newAssignee, $newTsrId);

        $task->update($data);

        return response()->json($task->fresh());
    }

    public function start(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can change the workflow status.');
        }

        try {
            $task->start();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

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

    /**
     * Disable ("skip") a task for this project only — never touches the source
     * template. The cascade opens whatever comes next. admin/PM only.
     */
    public function skip(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can change the workflow status.');
        }

        try {
            $task->skip();
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($task->fresh()->load(['subtasks', 'dependents']));
    }

    /** Re-enable a previously disabled task. admin/PM only. */
    public function unskip(WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can change the workflow status.');
        }

        try {
            $task->unskip();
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
     *
     * Preloads the whole DAG of this workflow into an in-memory adjacency
     * map (`task_id → [dependent_ids]`). Before the optimisation each BFS
     * hop fired its own SQL — pathological for tightly-connected DAGs.
     */
    private function wouldCreateCycle(WorkflowTask $task, array $prereqIds): bool
    {
        if (empty($prereqIds)) {
            return false;
        }

        // adjacency = task_id → list of dependents (downstream tasks).
        // Edge is stored as (task_id, depends_on_task_id) in the pivot, so
        // "what does X unlock?" = rows where depends_on_task_id = X.
        $adjacency = [];
        \Illuminate\Support\Facades\DB::table('workflow_task_dependencies')
            ->join('workflow_tasks', 'workflow_tasks.id', '=', 'workflow_task_dependencies.task_id')
            ->where('workflow_tasks.workflow_id', $task->workflow_id)
            ->select('workflow_task_dependencies.task_id as task_id',
                     'workflow_task_dependencies.depends_on_task_id as upstream_id')
            ->get()
            ->each(function ($row) use (&$adjacency) {
                $adjacency[(int) $row->upstream_id][] = (int) $row->task_id;
            });

        $visited = [];
        $queue   = $prereqIds;
        while (! empty($queue)) {
            $current = (int) array_shift($queue);
            if (isset($visited[$current])) continue;
            $visited[$current] = true;
            if ($current === (int) $task->id) {
                return true;
            }
            foreach ($adjacency[$current] ?? [] as $n) {
                if (! isset($visited[$n])) $queue[] = $n;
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

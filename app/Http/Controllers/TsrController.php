<?php

namespace App\Http\Controllers;

use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\WorkflowTask;
use App\Services\FactorCalculator;
use App\Services\TaskScheduler;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TsrController extends Controller
{
    private function authorizeManager(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            throw new AuthorizationException('Only admin or PM can manage the TSR catalog.');
        }
    }

    /**
     * TSR catalog reads: admin/PM use it to manage, the rest (engineer,
     * freelancer, BD, accountant) use it for the task dropdown on /sheet
     * and the eligibility chips. Open to every authenticated user — but
     * still behind auth, not anonymous.
     */
    private function authorizeReader(): void
    {
        if (! Auth::check()) {
            throw new AuthorizationException('Auth required.');
        }
    }

    public function index(): JsonResponse
    {
        $this->authorizeReader();
        return response()->json(Tsr::with('eligibleUsers:id,name,role')->orderBy('order')->orderBy('name')->get());
    }

    /**
     * Admin/PM drag-and-drop ordering of the catalog (/tsr-page). The body
     * carries the ids in their new order; we stamp `order` = 1..N. The main
     * and subtask tables reorder independently, each sending its own id list.
     */
    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:tsrs,id'],
        ]);

        DB::transaction(function () use ($data) {
            foreach (array_values($data['ids']) as $i => $id) {
                Tsr::where('id', $id)->update(['order' => $i + 1]);
            }
        });

        return response()->json(['ok' => true, 'count' => count($data['ids'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'                => ['required', 'string', 'max:255'],
            'description'         => ['nullable', 'string'],
            'method'              => ['nullable', Rule::in(['Resp', 'waterfall', 'agile', 'ops', 'Finance', 'accounting', 'leave', 'Client Meeting'])],
            'kind'                => ['sometimes', Rule::in(['main', 'subtask'])],
            'parent_tsr_id'       => ['nullable', 'integer', 'exists:tsrs,id'],
            'expect_hours'        => ['nullable', 'integer', 'min:0'],
            'actual_hours'        => ['nullable', 'integer', 'min:0'],
            'factor'              => ['nullable', 'numeric'],
            'est_hours'           => ['nullable', 'integer', 'min:0'],
            'KPI'                 => ['nullable', 'integer'],
            'case'                => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            'notification_cycle'  => ['nullable', 'integer', 'min:1'],
            'eligible_user_ids'   => ['sometimes', 'array'],
            'eligible_user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        $kind = $data['kind'] ?? 'main';

        if ($kind === 'subtask') {
            // Subtask TSRs are pure labels: no hours, method inherited from
            // parent. Force-clear those so the catalog stays consistent.
            $data['expect_hours'] = 0;
            $data['actual_hours'] = null;
            $data['method']       = null;
        } else {
            // Main TSRs must have hours + method, and don't sit under a parent.
            if (! isset($data['expect_hours'])) {
                return response()->json(['message' => 'Main TSRs need client hours.'], 422);
            }
            if (empty($data['method'])) {
                return response()->json(['message' => 'Main TSRs need a method.'], 422);
            }
            $data['parent_tsr_id'] = null;
        }

        $userIds = $data['eligible_user_ids'] ?? [];
        unset($data['eligible_user_ids']);

        // New TSRs land at the end of the catalog order.
        $data['order'] = (int) Tsr::max('order') + 1;

        $tsr = Tsr::create($data);
        $tsr->eligibleUsers()->sync($userIds);

        return response()->json($tsr->load('eligibleUsers:id,name,role'), 201);
    }

    public function show(Tsr $tsr): JsonResponse
    {
        $this->authorizeReader();
        return response()->json($tsr->load('eligibleUsers:id,name,role'));
    }

    public function update(Request $request, Tsr $tsr): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'                => ['sometimes', 'string', 'max:255'],
            'description'         => ['nullable', 'string'],
            'method'              => ['sometimes', 'nullable', Rule::in(['Resp', 'waterfall', 'agile', 'ops', 'Finance', 'accounting', 'leave', 'Client Meeting'])],
            'kind'                => ['sometimes', Rule::in(['main', 'subtask'])],
            'parent_tsr_id'       => ['sometimes', 'nullable', 'integer', 'exists:tsrs,id'],
            'expect_hours'        => ['sometimes', 'nullable', 'integer', 'min:0'],
            'actual_hours'        => ['nullable', 'integer', 'min:0'],
            'factor'              => ['nullable', 'numeric'],
            'est_hours'           => ['nullable', 'integer', 'min:0'],
            'KPI'                 => ['nullable', 'integer'],
            'case'                => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            'notification_cycle'  => ['sometimes', 'nullable', 'integer', 'min:1'],
            'eligible_user_ids'   => ['sometimes', 'array'],
            'eligible_user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        // Resolve the kind that the row will end up as (incoming or current).
        $newKind = $data['kind'] ?? $tsr->kind;

        // One-level hierarchy: a main TSR that already has subtask TSRs under
        // it can't itself become a subtask (subtasks can't own subtasks).
        if ($newKind === 'subtask' && $tsr->kind === 'main') {
            $childCount = Tsr::where('parent_tsr_id', $tsr->id)
                ->where('kind', 'subtask')
                ->count();
            if ($childCount > 0) {
                return response()->json([
                    'message' => "Can't convert \"{$tsr->name}\" to a subtask — it has {$childCount} subtask"
                        . ($childCount === 1 ? '' : 's')
                        . ' under it. Move or delete them first.',
                ], 422);
            }
        }

        if ($newKind === 'subtask') {
            $data['expect_hours'] = 0;
            $data['actual_hours'] = null;
            $data['method']       = null;
        } elseif (($data['kind'] ?? null) === 'main') {
            // Promoting subtask → main: clear the parent link.
            $data['parent_tsr_id'] = null;
        }

        // Wrap the update + cascade together. Without a transaction, two
        // concurrent requests editing the same TSR's kind/parent could race
        // — the second one's reparentLiveSubtasks could delete rows the
        // first one just moved.
        $tsr = DB::transaction(function () use ($tsr, $data) {
            if (array_key_exists('eligible_user_ids', $data)) {
                $tsr->eligibleUsers()->sync($data['eligible_user_ids']);
                unset($data['eligible_user_ids']);
            }

            $oldParentTsrId = $tsr->parent_tsr_id;
            $oldKind        = $tsr->kind;

            $tsr->update($data);

            // Propagate catalog edits to every live workflow that's already
            // using this subtask TSR:
            //   - parent_tsr_id changed → reparent each existing subtask row
            //     to the matching main task in its workflow (or detach if
            //     none).
            //   - kind flipped subtask → main → existing rows no longer
            //     make sense; drop them.
            if ($oldKind === 'subtask' && $tsr->kind === 'main') {
                Subtask::where('tsr_id', $tsr->id)->delete();
            } elseif ($tsr->kind === 'subtask' && (int) $tsr->parent_tsr_id !== (int) $oldParentTsrId) {
                $this->reparentLiveSubtasks($tsr);
            }

            // Cost inputs changed → cascade to every LIVE task built from this
            // TSR, same as the /rules editor. Without this, existing tasks keep
            // stale K (and stale Q for actual_hours edits). The TSR catalog is
            // the source of truth, so a correction here must follow through.
            // Settled (done/skipped) tasks are left as invoiced history.
            if ($tsr->wasChanged(['expect_hours', 'actual_hours', 'factor'])) {
                $factor    = app(FactorCalculator::class);
                $scheduler = TaskScheduler::fromConfig();
                $assignees = [];
                WorkflowTask::where('tsr_id', $tsr->id)
                    ->whereNotIn('status', ['done', 'skipped'])
                    ->with('workflow.project.client')
                    ->cursor()
                    ->each(function (WorkflowTask $task) use ($tsr, $factor, &$assignees) {
                        // K depends on expect_hours; recompute it. (A no-op save
                        // when only actual_hours/factor moved — Q handled below.)
                        $task->expected_hours = $factor->clientHours((float) ($tsr->expect_hours ?? 0), $task);
                        $task->save();
                        if ($task->assigned_to) {
                            $assignees[$task->assigned_to] = true;
                        }
                    });
                // actual_hours / factor move Q (real-effort base) + KPI but not
                // K, so a no-op K save won't reschedule — do it explicitly.
                foreach (array_keys($assignees) as $uid) {
                    $scheduler->recomputeAssigneeQueue((int) $uid);
                }
            }

            return $tsr;
        });

        return response()->json($tsr->load('eligibleUsers:id,name,role'));
    }

    /**
     * Walk every Subtask row that points at this catalog TSR and move it
     * under the matching main WorkflowTask in its workflow. If the new
     * parent main task doesn't exist in that workflow, the subtask is
     * detached (deleted) — it has no rightful home.
     *
     * Batch-loaded: gather all affected workflows, then resolve every
     * potential new parent in one query keyed by workflow_id. Without this,
     * a TSR reparent across N workflows fired N queries inside the each()
     * loop.
     */
    private function reparentLiveSubtasks(Tsr $subtaskTsr): void
    {
        if (! $subtaskTsr->parent_tsr_id) {
            // Subtask points nowhere — nothing in any workflow can host it.
            Subtask::where('tsr_id', $subtaskTsr->id)->delete();
            return;
        }

        $subs = Subtask::with('parent:id,workflow_id')
            ->where('tsr_id', $subtaskTsr->id)
            ->get();
        if ($subs->isEmpty()) return;

        // One query: every candidate new parent across every workflow that
        // currently has a stranded subtask. Keyed by workflow_id for O(1)
        // lookup inside the loop.
        $workflowIds = $subs->pluck('parent.workflow_id')->filter()->unique()->all();
        $newParents = WorkflowTask::whereIn('workflow_id', $workflowIds)
            ->where('tsr_id', $subtaskTsr->parent_tsr_id)
            ->get()
            ->keyBy('workflow_id');

        foreach ($subs as $sub) {
            $workflowId = $sub->parent?->workflow_id;
            if (! $workflowId) {
                $sub->delete();
                continue;
            }
            $newParent = $newParents->get($workflowId);
            if (! $newParent) {
                $sub->delete();
                continue;
            }

            $sub->update(['task_id' => $newParent->id]);

            // Align the subtask's status with its new parent's:
            //  - parent open / in_progress AND subtask locked
            //    → open the subtask + notify the assignee.
            //  - parent done AND subtask not done → bump parent
            //    back to in_progress (invariant: all subs done first).
            $sub->refresh();
            if (in_array($newParent->status, ['open', 'in_progress'], true)
                && $sub->status === 'locked') {
                $sub->open();
            }
            if ($newParent->status === 'done' && $sub->status !== 'done') {
                $newParent->update([
                    'status'       => 'in_progress',
                    'completed_at' => null,
                ]);
            }
        }
    }

    public function destroy(Tsr $tsr): JsonResponse
    {
        $this->authorizeManager();

        $tsr->delete();

        return response()->json(null, 204);
    }
}

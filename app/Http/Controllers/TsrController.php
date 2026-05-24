<?php

namespace App\Http\Controllers;

use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\WorkflowTask;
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

    public function index(): JsonResponse
    {
        return response()->json(Tsr::with('eligibleUsers:id,name,role')->orderBy('name')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'                => ['required', 'string', 'max:255'],
            'description'         => ['nullable', 'string'],
            'method'              => ['nullable', Rule::in(['Resp', 'waterfall', 'agile', 'ops', 'Finance', 'leave', 'Client Meeting'])],
            'kind'                => ['sometimes', Rule::in(['main', 'subtask'])],
            'parent_tsr_id'       => ['nullable', 'integer', 'exists:tsrs,id'],
            'expect_hours'        => ['nullable', 'integer', 'min:0'],
            'actual_hours'        => ['nullable', 'integer', 'min:0'],
            'factor'              => ['nullable', 'numeric'],
            'est_hours'           => ['nullable', 'integer', 'min:0'],
            'KPI'                 => ['nullable', 'integer'],
            'case'                => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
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

        $tsr = Tsr::create($data);
        $tsr->eligibleUsers()->sync($userIds);

        return response()->json($tsr->load('eligibleUsers:id,name,role'), 201);
    }

    public function show(Tsr $tsr): JsonResponse
    {
        return response()->json($tsr->load('eligibleUsers:id,name,role'));
    }

    public function update(Request $request, Tsr $tsr): JsonResponse
    {
        $this->authorizeManager();

        $data = $request->validate([
            'name'                => ['sometimes', 'string', 'max:255'],
            'description'         => ['nullable', 'string'],
            'method'              => ['sometimes', 'nullable', Rule::in(['Resp', 'waterfall', 'agile', 'ops', 'Finance', 'leave', 'Client Meeting'])],
            'kind'                => ['sometimes', Rule::in(['main', 'subtask'])],
            'parent_tsr_id'       => ['sometimes', 'nullable', 'integer', 'exists:tsrs,id'],
            'expect_hours'        => ['sometimes', 'nullable', 'integer', 'min:0'],
            'actual_hours'        => ['nullable', 'integer', 'min:0'],
            'factor'              => ['nullable', 'numeric'],
            'est_hours'           => ['nullable', 'integer', 'min:0'],
            'KPI'                 => ['nullable', 'integer'],
            'case'                => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            'eligible_user_ids'   => ['sometimes', 'array'],
            'eligible_user_ids.*' => ['integer', 'exists:users,id'],
        ]);

        // Resolve the kind that the row will end up as (incoming or current).
        $newKind = $data['kind'] ?? $tsr->kind;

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

            return $tsr;
        });

        return response()->json($tsr->load('eligibleUsers:id,name,role'));
    }

    /**
     * Walk every Subtask row that points at this catalog TSR and move it
     * under the matching main WorkflowTask in its workflow. If the new
     * parent main task doesn't exist in that workflow, the subtask is
     * detached (deleted) — it has no rightful home.
     */
    private function reparentLiveSubtasks(Tsr $subtaskTsr): void
    {
        if (! $subtaskTsr->parent_tsr_id) {
            // Subtask points nowhere — nothing in any workflow can host it.
            Subtask::where('tsr_id', $subtaskTsr->id)->delete();
            return;
        }

        Subtask::with('parent:id,workflow_id')
            ->where('tsr_id', $subtaskTsr->id)
            ->get()
            ->each(function (Subtask $sub) use ($subtaskTsr) {
                $workflowId = $sub->parent?->workflow_id;
                if (! $workflowId) {
                    $sub->delete();
                    return;
                }
                $newParent = WorkflowTask::where('workflow_id', $workflowId)
                    ->where('tsr_id', $subtaskTsr->parent_tsr_id)
                    ->first();

                if ($newParent) {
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
                } else {
                    $sub->delete();
                }
            });
    }

    public function destroy(Tsr $tsr): JsonResponse
    {
        $this->authorizeManager();

        $tsr->delete();

        return response()->json(null, 204);
    }
}

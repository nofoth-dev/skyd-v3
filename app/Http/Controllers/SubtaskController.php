<?php

namespace App\Http\Controllers;

use App\Models\Subtask;
use App\Models\Tsr;
use App\Models\WorkflowTask;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SubtaskController extends Controller
{
    private function canManageWorkflow(): bool
    {
        return Auth::user()?->hasRole('admin', 'pm') ?? false;
    }

    /**
     * Reject an assignee who isn't on the subtask TSR's eligibility list.
     * Empty list = "open to anyone" (no restriction).
     */
    private function assertAssigneeEligible(?int $assignedTo, ?int $tsrId, string $field = 'assigned_to'): void
    {
        if (! $assignedTo || ! $tsrId) {
            return;
        }
        $tsr = Tsr::with('eligibleUsers:id,name')->find($tsrId);
        if (! $tsr) return;
        $allowed = $tsr->eligibleUsers->pluck('id')->all();
        if (empty($allowed)) {
            return; // open to anyone
        }
        if (! in_array((int) $assignedTo, array_map('intval', $allowed), true)) {
            $names = $tsr->eligibleUsers->pluck('name')->implode(', ');
            throw ValidationException::withMessages([
                $field => "This subtask TSR is only assignable to: {$names}. Update eligibility on the TSR catalog if you need someone else.",
            ]);
        }
    }

    public function store(Request $request, WorkflowTask $task): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can add subtasks.');
        }

        $data = $request->validate([
            'tsr_id'        => ['nullable', 'exists:tsrs,id'],
            'name'          => ['required', 'string', 'max:255'],
            'description'   => ['nullable', 'string'],
            'order'         => ['sometimes', 'integer', 'min:0'],
            'assigned_to'   => ['nullable', 'exists:users,id'],
            'assigned_date' => ['nullable', 'date'],
        ]);

        $data['task_id'] = $task->id;
        // If the parent has already been opened, the new subtask should join
        // it at the same level instead of staying locked.
        $data['status'] = in_array($task->status, ['open', 'in_progress'], true) ? 'open' : 'locked';

        $this->assertAssigneeEligible(
            $data['assigned_to'] ?? null,
            $data['tsr_id'] ?? null,
        );

        $sub = Subtask::create($data);

        return response()->json($sub->fresh()->load('assignee:id,name', 'tsr:id,name,kind'), 201);
    }

    public function update(Request $request, Subtask $subtask): JsonResponse
    {
        $user = Auth::user();
        $isManager = $this->canManageWorkflow();
        $isAssignee = $user && (int) $subtask->assigned_to === (int) $user->id;

        if (! $isManager) {
            if (! $isAssignee) {
                throw new AuthorizationException('Only the assigned engineer can update their subtask status.');
            }
            if ($subtask->status === 'locked') {
                throw new AuthorizationException('This subtask is locked until the parent task is open.');
            }
            if ($subtask->employee_status === 'done') {
                throw new AuthorizationException('Subtask is marked done. Ask admin/PM to reopen it.');
            }
            $data = $request->validate([
                'employee_status' => ['required', Rule::in(['to_do', 'in_progress', 'done'])],
            ]);
            $subtask->update($data);

            return response()->json($subtask->fresh());
        }

        $data = $request->validate([
            'name'            => ['sometimes', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            'order'           => ['sometimes', 'integer', 'min:0'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'tsr_id'          => ['nullable', 'exists:tsrs,id'],
            'assigned_date'   => ['nullable', 'date'],
            // Admin/PM set the subtask's case (edit/redesign) directly — there's
            // no engineer request flow anymore.
            'case'            => ['sometimes', Rule::in(['Normal', 'edit', 'redesign'])],
            // R (actual delivery) — subtasks are scheduled now, so admin/PM can
            // override it; the saved hook recomputes the assignee chain.
            'manual_override_finish' => ['nullable', 'date'],
            'employee_status' => ['sometimes', Rule::in(['to_do', 'in_progress', 'done'])],
            // Coordination "data sent" flag — manual, admin/PM only.
            'coordination_sent' => ['sometimes', 'boolean'],
        ]);

        // Use the new tsr_id if one's in the payload, else the existing one
        // — gate the assignee either way.
        $this->assertAssigneeEligible(
            array_key_exists('assigned_to', $data) ? $data['assigned_to'] : $subtask->assigned_to,
            array_key_exists('tsr_id', $data) ? $data['tsr_id'] : $subtask->tsr_id,
        );

        $subtask->update($data);

        return response()->json($subtask->fresh());
    }

    public function complete(Subtask $subtask): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can mark subtasks done.');
        }

        // Auto-stamp R (actual delivery) on completion unless already set, so
        // S/T reflect the real finish — mirrors WorkflowTask::complete(). The
        // saved hook then recomputes the assignee's chain.
        $subtask->update([
            'status'                 => 'done',
            'started_at'             => $subtask->started_at ?? now(),
            'completed_at'           => now(),
            'manual_override_finish' => $subtask->manual_override_finish ?? now(),
        ]);

        // The completed subtask now settles in its assignee's chain — recompute
        // so everything after it shifts (explicit in case R was pre-set and the
        // saved hook's watched-field check didn't fire).
        if ($subtask->assigned_to) {
            \App\Services\TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $subtask->assigned_to);
        }

        // When this was the LAST pending subtask, auto-close the parent phase:
        // WorkflowTask::complete() stamps R (actual delivery), recomputes S/T,
        // and cascades to open the next phase — so admin/PM don't need a
        // separate "Mark done" click once all the real work (the subtasks) is
        // approved. Guarded so it never fights the hold freeze or double-fires.
        $parent        = $subtask->parent()->first();
        $parentCompleted = false;
        if ($parent
            && in_array($parent->status, ['open', 'in_progress'], true)
            && ! $parent->projectOnHold()
            && ! $parent->subtasks()->whereIn('status', ['locked', 'open', 'in_progress'])->exists()) {
            $parent->complete();
            $parentCompleted = true;
        }

        return response()->json([
            'subtask'          => $subtask->fresh(),
            'parent_completed' => $parentCompleted,
        ]);
    }

    public function destroy(Subtask $subtask): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can delete subtasks.');
        }
        $subtask->delete();

        return response()->json(null, 204);
    }

    /** Disable ("skip") a single subtask for this project only. admin/PM only. */
    public function skip(Subtask $subtask): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can disable subtasks.');
        }
        $subtask->skip();

        return response()->json($subtask->fresh());
    }

    /** Re-enable a previously disabled subtask. admin/PM only. */
    public function unskip(Subtask $subtask): JsonResponse
    {
        if (! $this->canManageWorkflow()) {
            throw new AuthorizationException('Only admin/PM can re-enable subtasks.');
        }
        $subtask->unskip();

        return response()->json($subtask->fresh());
    }
}

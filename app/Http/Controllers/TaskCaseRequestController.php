<?php

namespace App\Http\Controllers;

use App\Models\Subtask;
use App\Models\TaskCaseRequest;
use App\Models\User;
use App\Models\WorkflowTask;
use App\Notifications\CaseRequestCreatedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

class TaskCaseRequestController extends Controller
{
    /**
     * Engineer submits a request to change a task's case to edit/redesign.
     * Admins/PMs don't use this — they change `case` directly via PATCH /tasks/{id}.
     */
    public function store(Request $request, WorkflowTask $task): JsonResponse
    {
        $user = Auth::user();

        // Engineer must be the assignee on the task (or the requester, for freelancers).
        if ($task->assigned_to !== $user->id && ! $user->hasRole('admin', 'pm')) {
            return response()->json(['message' => 'You can only request changes on tasks assigned to you.'], 403);
        }

        // Block stacking pending requests for the same task.
        if ($task->caseRequests()->where('status', 'pending')->exists()) {
            return response()->json(['message' => 'There is already a pending request on this task.'], 422);
        }

        $data = $request->validate([
            'to_case' => ['required', Rule::in(['edit', 'redesign'])],
            'reason'  => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $req = TaskCaseRequest::create([
            'task_id'      => $task->id,
            'requested_by' => $user->id,
            'from_case'    => $task->case,
            'to_case'      => $data['to_case'],
            'reason'       => $data['reason'],
            'status'       => 'pending',
        ]);

        // Notify all admins and PMs — include users whose admin/pm role is
        // secondary (via user_roles), otherwise multi-role reviewers silently
        // miss notifications.
        $reviewers = User::query()
            ->where('id', '!=', $user->id)
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
            })
            ->get();
        if ($reviewers->isNotEmpty()) {
            Notification::send($reviewers, new CaseRequestCreatedNotification($req->load('task.workflow.project', 'requester')));
        }

        return response()->json($req->load('task.workflow.project', 'requester'), 201);
    }

    /**
     * Engineer requests an edit/redesign on a single SUBTASK (used when the
     * phase has subtasks — the request is per-subtask, not whole-phase).
     * Approval spawns a rework subtask. {@see TaskCaseRequest::approve}.
     */
    public function storeForSubtask(Request $request, Subtask $subtask): JsonResponse
    {
        $user = Auth::user();

        if ($subtask->assigned_to !== $user->id && ! $user->hasRole('admin', 'pm')) {
            return response()->json(['message' => 'You can only request changes on subtasks assigned to you.'], 403);
        }

        // A rework subtask can't itself be reworked (no rework-of-a-rework).
        if ($subtask->reworked_from_id !== null) {
            return response()->json(['message' => 'This subtask is already a rework — re-do it directly.'], 422);
        }

        // One pending request per subtask.
        if ($subtask->caseRequests()->where('status', 'pending')->exists()) {
            return response()->json(['message' => 'There is already a pending request on this subtask.'], 422);
        }

        $data = $request->validate([
            'to_case' => ['required', Rule::in(['edit', 'redesign'])],
            'reason'  => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $req = TaskCaseRequest::create([
            'task_id'      => $subtask->task_id,
            'subtask_id'   => $subtask->id,
            'requested_by' => $user->id,
            'from_case'    => $subtask->case ?? 'Normal',
            'to_case'      => $data['to_case'],
            'reason'       => $data['reason'],
            'status'       => 'pending',
        ]);

        $reviewers = User::query()
            ->where('id', '!=', $user->id)
            ->where(function ($q) {
                $q->whereIn('role', ['admin', 'pm'])
                  ->orWhereHas('secondaryRoles', fn ($r) => $r->whereIn('role', ['admin', 'pm']));
            })
            ->get();
        if ($reviewers->isNotEmpty()) {
            Notification::send($reviewers, new CaseRequestCreatedNotification($req->load('task.workflow.project', 'subtask', 'requester')));
        }

        return response()->json($req->load('task.workflow.project', 'subtask', 'requester'), 201);
    }

    /**
     * Admin/PM apply an edit/redesign DIRECTLY (no engineer request, no separate
     * approval step) — records the change and approves it in one shot, which
     * spawns a rework TASK (the original is preserved). {@see TaskCaseRequest::approve}.
     */
    public function reworkTask(Request $request, WorkflowTask $task): JsonResponse
    {
        $this->authorizeReviewer();
        $data = $request->validate(['to_case' => ['required', Rule::in(['edit', 'redesign'])]]);

        $req = TaskCaseRequest::create([
            'task_id'      => $task->id,
            'requested_by' => Auth::id(),
            'from_case'    => $task->case ?? 'Normal',
            'to_case'      => $data['to_case'],
            'reason'       => 'Rework applied directly by admin/PM.',
            'status'       => 'pending',
        ]);

        try {
            $req->approve(Auth::user());
        } catch (\DomainException $e) {
            $req->delete(); // never spawned — don't leave a dangling request
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Acting on the task (edit/redesign) IS the coordination decision —
        // re-anchor its reminder cycle so the recurring nudge goes quiet for
        // another full cycle. Quiet save: no scheduler/notification side-effects.
        $task->coordination_notified_at = now();
        $task->saveQuietly();

        return response()->json($req->fresh()->load('createdTask'), 201);
    }

    /** Same as {@see reworkTask} but spawns a rework SUBTASK. */
    public function reworkSubtask(Request $request, Subtask $subtask): JsonResponse
    {
        $this->authorizeReviewer();

        if ($subtask->reworked_from_id !== null) {
            return response()->json(['message' => 'This subtask is already a rework.'], 422);
        }
        $data = $request->validate(['to_case' => ['required', Rule::in(['edit', 'redesign'])]]);

        $req = TaskCaseRequest::create([
            'task_id'      => $subtask->task_id,
            'subtask_id'   => $subtask->id,
            'requested_by' => Auth::id(),
            'from_case'    => $subtask->case ?? 'Normal',
            'to_case'      => $data['to_case'],
            'reason'       => 'Rework applied directly by admin/PM.',
            'status'       => 'pending',
        ]);

        try {
            $req->approve(Auth::user());
        } catch (\DomainException $e) {
            $req->delete();
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Acting on the subtask re-anchors its coordination reminder cycle so
        // the recurring nudge pauses for another cycle. Quiet save — no hooks.
        $subtask->coordination_notified_at = now();
        $subtask->saveQuietly();

        return response()->json($req->fresh()->load('createdSubtask'), 201);
    }

    public function index(): JsonResponse
    {
        $this->authorizeReviewer();

        $pending = TaskCaseRequest::query()
            ->with(['task.workflow.project.client', 'task.tsr', 'subtask', 'requester'])
            ->where('status', 'pending')
            ->orderBy('created_at')
            ->get();

        $recent = TaskCaseRequest::query()
            ->with(['task.workflow.project.client', 'subtask', 'requester', 'reviewer'])
            ->whereIn('status', ['approved', 'rejected'])
            ->latest('reviewed_at')
            ->limit(20)
            ->get();

        return response()->json([
            'pending_count' => $pending->count(),
            'pending'       => $pending,
            'recent'        => $recent,
        ]);
    }

    public function approve(Request $request, TaskCaseRequest $caseRequest): JsonResponse
    {
        $this->authorizeReviewer();
        $this->assertNotSelfReview($caseRequest);

        $note = $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null;

        try {
            $caseRequest->approve(Auth::user(), $note);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($caseRequest->fresh()->load('task', 'requester', 'reviewer'));
    }

    /**
     * Admin/PM can edit the review note on an already-decided request without
     * changing the decision itself. The engineer is not re-notified.
     */
    public function updateNote(Request $request, TaskCaseRequest $caseRequest): JsonResponse
    {
        $this->authorizeReviewer();

        if (! in_array($caseRequest->status, ['approved', 'rejected'], true)) {
            return response()->json(['message' => 'Only decided requests have an editable review note.'], 422);
        }

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $caseRequest->update(['review_note' => $data['note'] ?? null]);

        return response()->json($caseRequest->fresh()->load('task', 'requester', 'reviewer'));
    }

    /**
     * Admin-only: permanently delete an old (decided) case request from the
     * history. PMs cannot delete — this prunes the audit trail, so it's
     * restricted to admins.
     */
    public function destroy(TaskCaseRequest $caseRequest): JsonResponse
    {
        if (! Auth::user()?->hasRole('admin')) {
            abort(403, 'Only admins can delete case requests.');
        }

        if ($caseRequest->status === 'pending') {
            return response()->json(['message' => 'Pending requests must be approved or rejected, not deleted.'], 422);
        }

        $caseRequest->delete();

        return response()->json(['deleted' => true]);
    }

    public function reject(Request $request, TaskCaseRequest $caseRequest): JsonResponse
    {
        $this->authorizeReviewer();
        $this->assertNotSelfReview($caseRequest);

        $note = $request->validate(['note' => ['nullable', 'string', 'max:1000']])['note'] ?? null;

        try {
            $caseRequest->reject(Auth::user(), $note);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($caseRequest->fresh()->load('task', 'requester', 'reviewer'));
    }

    private function authorizeReviewer(): void
    {
        if (! Auth::user()?->hasRole('admin', 'pm')) {
            abort(403, 'Only admins and PMs can review case requests.');
        }
    }

    /**
     * A PM with the engineer secondary role can technically file a request
     * on their own task and then approve it from /approvals — bypassing the
     * whole second-pair-of-eyes intent of the case-change flow. Refuse
     * decisions where the reviewer is also the requester.
     */
    private function assertNotSelfReview(TaskCaseRequest $caseRequest): void
    {
        $reviewerId = Auth::id();
        if ($reviewerId && (int) $caseRequest->requested_by === (int) $reviewerId) {
            abort(403, 'You filed this request. Another admin or PM must decide on it.');
        }
    }
}

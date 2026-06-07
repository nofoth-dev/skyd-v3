<?php

namespace App\Models;

use App\Notifications\CaseRequestDecidedNotification;
use App\Services\FactorCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class TaskCaseRequest extends Model
{
    protected $fillable = [
        'task_id',
        'subtask_id',
        'created_task_id',
        'created_subtask_id',
        'requested_by',
        'from_case',
        'to_case',
        'reason',
        'status',
        'reviewed_by',
        'review_note',
        'reviewed_at',
    ];

    protected $casts = [
        'reviewed_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'task_id');
    }

    /**
     * The rework task this request spawned on approval (the edit/redesign
     * re-do). Null while pending/rejected. {@see approve}.
     */
    public function createdTask(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'created_task_id');
    }

    /**
     * The subtask this request targets, when it's a subtask-level edit/redesign
     * (a phase with subtasks requests per-subtask). Null for main-task requests.
     */
    public function subtask(): BelongsTo
    {
        return $this->belongsTo(Subtask::class, 'subtask_id');
    }

    /** The rework subtask this request spawned on approval. {@see approve}. */
    public function createdSubtask(): BelongsTo
    {
        return $this->belongsTo(Subtask::class, 'created_subtask_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function approve(User $reviewer, ?string $note = null): void
    {
        if ($this->status !== 'pending') {
            throw new \DomainException('Request is not pending.');
        }

        // Subtask-level request (a phase with subtasks edits one subtask) →
        // spawn a rework SUBTASK rather than a rework main task.
        if ($this->subtask_id) {
            $this->approveSubtaskRework($reviewer, $note);
            $this->notifyRequester();
            return;
        }

        $original = $this->task()->first();

        // Hold freezes the whole project — spawning an open rework task would
        // defeat the pause. Resume the project first, then approve.
        if ($original?->projectOnHold()) {
            throw new \DomainException('Project is on hold — resume it before approving reworks.');
        }

        // No rework-of-a-rework chains: they double-count KPI and produce
        // confusing "X (edit) (edit)" names. Re-do a rework in place instead.
        if ($original?->reworked_from_id !== null) {
            throw new \DomainException('This task is already a rework — re-do it directly rather than spawning a rework of a rework.');
        }

        DB::transaction(function () use ($reviewer, $note) {
            // Re-fetch under a row lock and re-check pending so two concurrent
            // approvals can't both spawn a rework (check-then-act race).
            $locked = static::whereKey($this->getKey())->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                throw new \DomainException('Request is not pending.');
            }
            $original = $locked->task()->with('workflow.project')->first();

            // Spawn a SEPARATE rework task instead of mutating the original.
            // The original keeps its status and its KPI — the work was
            // legitimately delivered. The rework carries the new case
            // (edit/redesign) so it earns its own KPI on top: the scope change
            // is often the client's, not the engineer's, so they shouldn't lose
            // points for re-doing it. Admin/PM see which tasks were edited vs
            // redesigned via reworked_from_id.
            $nextOrder = (int) WorkflowTask::where('workflow_id', $original->workflow_id)->max('order') + 1;

            $rework = new WorkflowTask();
            $rework->workflow_id           = $original->workflow_id;
            $rework->reworked_from_id      = $original->id;
            $rework->name                  = $original->name . ' (' . $this->to_case . ')';
            $rework->tsr_id                = $original->tsr_id;
            $rework->case                  = $this->to_case;
            // Same engineer redoes their own delivery — intentional even if
            // their TSR eligibility was later narrowed (they did the original).
            $rework->assigned_to           = $original->assigned_to;
            $rework->employee_hours_factor = $original->employee_hours_factor;
            $rework->assigned_date         = now()->toDateString();
            $rework->order                 = $nextOrder;
            // Open immediately — the engineer asked for this re-work, so it
            // shouldn't sit locked behind the workflow's sequential gate.
            // openIfReady() only acts on 'locked' rows, so this stays open.
            $rework->status                = 'open';
            $rework->employee_status       = 'to_do';
            $rework->opened_at             = now();

            // For TSR-backed tasks the `creating` hook derives K from the TSR
            // baseline × the new case × priority. Custom (TSR-less) tasks carry
            // a hand-set K that the hook can't re-derive, so re-base the
            // original's K by swapping the case factor — otherwise the rework
            // would land with K = null and earn nothing.
            //   K = base × case × priority  ⇒  base×priority = K / fromCase
            //   rework K = (K / fromCase) × toCase
            if (! $original->tsr_id && $original->expected_hours !== null) {
                $calc = app(FactorCalculator::class);
                $from = $calc->caseFactor($original->case ?? 'Normal');
                $rework->expected_hours = $from > 0
                    ? round((float) $original->expected_hours / $from * $calc->caseFactor($this->to_case), 2)
                    : (float) $original->expected_hours;
            }

            $rework->save();

            // A phase whose subtasks just materialised must sit at in_progress,
            // not open — openIfReady() normally promotes it, but it early-returns
            // on this already-open row, so mirror the invariant here. (Schedule
            // fields don't change, so a quiet save is enough.)
            if ($rework->subtasks()->exists()) {
                $rework->status     = 'in_progress';
                $rework->started_at = now();
                $rework->saveQuietly();
            }

            // The original was delivered, so its workflow/project may already be
            // completed/done. There's active rework now, so reopen them — the
            // original TASK itself stays untouched (saveQuietly skips the
            // Workflow saved-hook so it isn't re-promoted straight back).
            $workflow = $original->workflow;
            if ($workflow && $workflow->status === 'completed') {
                $workflow->status = 'in_progress';
                $workflow->saveQuietly();
            }
            if ($workflow?->project && $workflow->project->status === 'done') {
                $workflow->project->status = 'in_progress';
                $workflow->project->saveQuietly();
            }

            $locked->update([
                'status'          => 'approved',
                'reviewed_by'     => $reviewer->id,
                'review_note'     => $note,
                'reviewed_at'     => now(),
                'created_task_id' => $rework->id,
            ]);

            // Keep $this in sync so notifyRequester() (outside the txn) and any
            // caller inspecting $this see the approved state.
            $this->setRawAttributes($locked->getAttributes(), true);
            $this->syncOriginal();
        });

        $this->notifyRequester();
    }

    /**
     * Approve a subtask-level edit/redesign: spawn a rework SUBTASK under the
     * same phase. The original subtask keeps its done state; the rework carries
     * the new case and a case-scaled slice of hours (slice × edit/redesign
     * factor), is assigned to the same engineer, and opens immediately. The
     * phase (and any closed workflow/project) reopens so the re-do can run.
     */
    protected function approveSubtaskRework(User $reviewer, ?string $note): void
    {
        $original = $this->subtask()->with('parent.workflow.project')->first();
        if (! $original) {
            throw new \DomainException('Subtask no longer exists.');
        }

        $parent = $original->parent;

        if ($parent?->projectOnHold()) {
            throw new \DomainException('Project is on hold — resume it before approving reworks.');
        }
        if ($original->reworked_from_id !== null) {
            throw new \DomainException('This subtask is already a rework — re-do it directly rather than spawning a rework of a rework.');
        }

        DB::transaction(function () use ($reviewer, $note, $original, $parent) {
            // Row-lock + re-check pending so two approvals can't both spawn.
            $locked = static::whereKey($this->getKey())->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                throw new \DomainException('Request is not pending.');
            }

            // Rework hours = the original slice rescaled by the case factor
            // (edit 0.27 / redesign 0.79), so a re-do reads as smaller work.
            $calc  = app(FactorCalculator::class);
            $from  = $calc->caseFactor($original->case ?? 'Normal');
            $to    = $calc->caseFactor($this->to_case);
            $hours = ($original->expected_hours !== null && $from > 0)
                ? round((float) $original->expected_hours / $from * $to, 2)
                : null;

            $nextOrder = (int) Subtask::where('task_id', $original->task_id)->max('order') + 1;

            $rework = new Subtask();
            $rework->task_id          = $original->task_id;
            $rework->reworked_from_id = $original->id;
            $rework->tsr_id           = $original->tsr_id;
            $rework->name             = $original->name . ' (' . $this->to_case . ')';
            $rework->case             = $this->to_case;
            $rework->assigned_to      = $original->assigned_to;
            $rework->assigned_date    = now()->toDateString();
            $rework->order            = $nextOrder;
            $rework->status           = 'open';
            $rework->employee_status  = 'to_do';
            $rework->opened_at        = now();
            $rework->save();

            // The creating hook nulls hours and rebalanceFor skips reworks, so
            // set the case-scaled slice explicitly (quiet save bypasses the
            // anti-tamper updating guard).
            if ($hours !== null) {
                $rework->expected_hours = $hours;
                $rework->saveQuietly();
            }

            // The rework is open work → the phase can't stay "done". Reopen it,
            // plus the workflow/project if the original delivery had closed them.
            if ($parent && $parent->status === 'done') {
                $parent->status     = 'in_progress';
                $parent->started_at = $parent->started_at ?? now();
                $parent->saveQuietly();
            }
            $workflow = $parent?->workflow;
            if ($workflow && $workflow->status === 'completed') {
                $workflow->status = 'in_progress';
                $workflow->saveQuietly();
            }
            if ($workflow?->project && $workflow->project->status === 'done') {
                $workflow->project->status = 'in_progress';
                $workflow->project->saveQuietly();
            }

            $locked->update([
                'status'             => 'approved',
                'reviewed_by'        => $reviewer->id,
                'review_note'        => $note,
                'reviewed_at'        => now(),
                'created_subtask_id' => $rework->id,
            ]);

            $this->setRawAttributes($locked->getAttributes(), true);
            $this->syncOriginal();
        });
    }

    public function reject(User $reviewer, ?string $note = null): void
    {
        if ($this->status !== 'pending') {
            throw new \DomainException('Request is not pending.');
        }

        // Approve uses a transaction; reject should match for consistency
        // — the status flip and the audit fields are conceptually one
        // event. Cheap insurance even though reject doesn't cascade today.
        DB::transaction(function () use ($reviewer, $note) {
            $this->update([
                'status'      => 'rejected',
                'reviewed_by' => $reviewer->id,
                'review_note' => $note,
                'reviewed_at' => now(),
            ]);
        });

        $this->notifyRequester();
    }

    protected function notifyRequester(): void
    {
        $user = $this->requester()->first();
        if (! $user) return;

        $this->loadMissing(['task.workflow.project']);
        Notification::send($user, new CaseRequestDecidedNotification($this));
    }
}

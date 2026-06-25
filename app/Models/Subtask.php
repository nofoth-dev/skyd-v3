<?php

namespace App\Models;

use App\Notifications\SubtaskAssignedNotification;
use App\Notifications\SubtaskOpenedNotification;
use App\Services\TaskScheduler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Notification;

/**
 * A subtask under a main WorkflowTask. Carries only what it actually owns —
 * name, assignee, scheduling, status, and a slice of the parent's hours.
 * Case / method / factor live on the parent main task, not here.
 */
class Subtask extends Model
{
    protected $fillable = [
        'task_id',
        'tsr_id',
        'reworked_from_id',
        'assigned_to',
        'name',
        'description',
        'order',
        'status',
        'status_before_hold',
        'case',
        'employee_status',
        'assigned_date',
        'expected_hours',
        'client_expected_finish',
        'actual_expected_finish',
        'manual_override_finish',
        'delay_working_days',
        'opened_at',
        'started_at',
        'completed_at',
        // Coordination feature — see WorkflowTask. Manual "sent" flag + the
        // recurring-reminder guard; both kept out of the `saved`-hook $watched
        // list so they never trigger a reschedule.
        'coordination_sent',
        'coordination_notified_at',
        // When the engineer marked this subtask done — the reminder cycle anchor.
        'employee_done_at',
    ];

    protected $casts = [
        'assigned_date'          => 'date',
        'expected_hours'         => 'decimal:2',
        'client_expected_finish' => 'datetime',
        'actual_expected_finish' => 'datetime',
        'manual_override_finish' => 'datetime',
        'opened_at'              => 'datetime',
        'started_at'             => 'datetime',
        'completed_at'           => 'datetime',
        'coordination_sent'      => 'boolean',
        'coordination_notified_at' => 'datetime',
        'employee_done_at'       => 'datetime',
    ];

    protected static function booted(): void
    {
        // Picking an assignee auto-stamps the assigned date when none is set yet
        // (mirrors WorkflowTask — assignment shouldn't need a separate date step).
        static::saving(function (Subtask $sub) {
            if ($sub->assigned_to !== null && $sub->assigned_date === null) {
                $sub->assigned_date = now()->toDateString();
            }

            // Stamp when the engineer marks this subtask done — the coordination
            // reminder cycle counts from here (mirrors WorkflowTask). On reopen,
            // clear BOTH anchors so a re-done starts a clean cycle (else a stale
            // coordination_notified_at would pre-empt the fresh employee_done_at).
            if ($sub->employee_status === 'done') {
                $sub->employee_done_at ??= now();
                // R (actual delivery) anchors here too so S/T compute the moment
                // the engineer marks the subtask done (mirrors WorkflowTask).
                // ??= preserves a manual R; SubtaskController::complete's own
                // `?? now()` is then a no-op. manual_override_finish is a watched
                // field, so this save recomputes the assignee's merged chain.
                $sub->manual_override_finish ??= now();
            } else {
                $sub->employee_done_at = null;
                $sub->coordination_notified_at = null;
            }
        });

        // New subtask → defer slice computation to created() once siblings can
        // see the new row.
        static::creating(function (Subtask $sub) {
            $sub->expected_hours = null;
        });

        // Subtask hours are parent-owned — computed by rebalanceFor (which saves
        // quietly with an exact largest-remainder split). A normal update (e.g.
        // a status change) must NOT recompute the slice, or it would reintroduce
        // the even-split rounding drift (round(K/n) per slice doesn't re-sum to
        // K). Just guard against tampering: revert any incoming hours change.
        static::updating(function (Subtask $sub) {
            if ($sub->isDirty('expected_hours')) {
                $sub->expected_hours = $sub->getOriginal('expected_hours');
            }
        });

        static::created(function (Subtask $sub) {
            self::rebalanceFor($sub->task_id);
        });

        // If a subtask gets reparented to a different main task (e.g. the
        // catalog's parent_tsr_id was edited), rebalance hours on BOTH ends:
        // the old parent now has one fewer subtask, the new one has more.
        static::updated(function (Subtask $sub) {
            if ($sub->wasChanged('task_id')) {
                $previous = $sub->getOriginal('task_id');
                if ($previous && $previous !== $sub->task_id) {
                    self::rebalanceFor($previous);
                }
                self::rebalanceFor($sub->task_id);
            }
        });

        static::deleted(function (Subtask $sub) {
            self::rebalanceFor($sub->task_id);
        });

        // Whenever a subtask's schedule-affecting field moves, recompute its
        // own scheduling and the assignee queue.
        static::saved(function (Subtask $sub) {
            $changes = array_keys($sub->getChanges());

            // Notify the engineer the moment they're put on a subtask, even
            // if the row's still locked behind a sibling. Mirrors the same
            // "assigned vs. opened" split on WorkflowTask — distinct from
            // notifyAssignee() which fires when the subtask opens.
            $assignedToChanged = in_array('assigned_to', $changes, true)
                || ($sub->wasRecentlyCreated && $sub->assigned_to);
            if ($assignedToChanged && $sub->assigned_to) {
                $sub->notifyNewlyAssigned();
            }

            // On INSERT getChanges() is empty even though everything was just
            // persisted, so let a freshly-created assigned subtask through too
            // (mirrors WorkflowTask) — otherwise it would never get its P/Q/S.
            $watched = ['assigned_to', 'assigned_date', 'expected_hours', 'manual_override_finish'];
            if (! $sub->wasRecentlyCreated && ! array_intersect($watched, $changes)) {
                return;
            }
            // Subtasks chain into their assignee's merged queue, so recompute it
            // (P/Q/S for this subtask + everything after it). On reassignment,
            // the old assignee's chain has a hole — recompute both.
            $scheduler = TaskScheduler::fromConfig();
            $old = $sub->getOriginal('assigned_to');
            if ($old && (int) $old !== (int) $sub->assigned_to) {
                $scheduler->recomputeAssigneeQueue((int) $old);
            }
            if ($sub->assigned_to) {
                $scheduler->recomputeAssigneeQueue($sub->assigned_to);
            }
        });

        // Mirror WorkflowTask::deleting — recursively delete this subtask's
        // reworks so deleting a rework-origin never leaves orphans whose
        // reworked_from_id goes null (which would silently fold the ex-rework
        // back into the equal-K slice and drift the parent's hour/KPI split).
        static::deleting(function (Subtask $sub) {
            $sub->reworks()->each(fn (Subtask $rework) => $rework->delete());
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'task_id');
    }

    /**
     * The original subtask this row is a rework of (set when an edit/redesign
     * request on a subtask is approved). Null for ordinary subtasks.
     */
    public function reworkedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reworked_from_id');
    }

    /** Rework subtasks spawned off this one (inverse of {@see reworkedFrom}). */
    public function reworks()
    {
        return $this->hasMany(self::class, 'reworked_from_id');
    }

    /** Case-change requests filed against this subtask. */
    public function caseRequests()
    {
        return $this->hasMany(TaskCaseRequest::class, 'subtask_id')->latest();
    }

    /**
     * Move a locked subtask to open + ping its assignee. Used both when the
     * parent phase opens and when a catalog reparent lands a subtask under
     * an already-active parent.
     */
    public function open(): bool
    {
        if ($this->status !== 'locked') {
            return false;
        }
        $this->update([
            'status'    => 'open',
            'opened_at' => now(),
        ]);
        $this->notifyAssignee();
        return true;
    }

    /**
     * Disable this single subtask for this project only. It drops out of the
     * merged scheduler queue and stops blocking the parent phase (a `skipped`
     * subtask is not counted among the phase's pending children), so the phase
     * still finishes once its OTHER subtasks are done. Reversible via unskip().
     * Hours stay parent-owned; we don't auto-close the phase here — disabling
     * the last active subtask leaves the phase settled-and-open for the manager
     * to approve, exactly as the coordination board already surfaces it.
     */
    public function skip(): void
    {
        if (in_array($this->status, ['done', 'skipped'], true)) {
            return;
        }
        $assignee = $this->assigned_to;
        $this->status = 'skipped';
        $this->saveQuietly();

        if ($assignee) {
            TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $assignee);
        }
    }

    /**
     * Re-enable a disabled subtask. It rejoins the phase at the phase's current
     * level: `open` if the phase is live, otherwise `locked` until the phase
     * opens. Hours and queue re-flow for the assignee.
     */
    public function unskip(): void
    {
        if ($this->status !== 'skipped') {
            return;
        }
        $parent       = $this->parent()->first();
        $parentActive = $parent && in_array($parent->status, ['open', 'in_progress'], true);

        $this->status    = $parentActive ? 'open' : 'locked';
        $this->opened_at = $parentActive ? ($this->opened_at ?? now()) : $this->opened_at;
        $this->saveQuietly();

        if ($parentActive) {
            $this->notifyAssignee();
        }
        if ($this->assigned_to) {
            TaskScheduler::fromConfig()->recomputeAssigneeQueue((int) $this->assigned_to);
        }
    }

    public function notifyAssignee(): void
    {
        if (! $this->assigned_to || $this->status !== 'open') {
            return;
        }
        $user = $this->assignee()->first();
        if (! $user) return;

        $this->loadMissing(['parent.workflow.project.client']);
        Notification::send($user, new SubtaskOpenedNotification($this));
    }

    /**
     * Mirror WorkflowTask::notifyNewlyAssigned — ping the engineer the
     * moment the subtask lands on their queue, regardless of status.
     */
    public function notifyNewlyAssigned(): void
    {
        if (! $this->assigned_to) {
            return;
        }
        $user = $this->assignee()->first();
        if (! $user) return;

        $this->loadMissing(['parent.workflow.project.client']);
        Notification::send($user, new SubtaskAssignedNotification($this));
    }

    public function tsr(): BelongsTo
    {
        return $this->belongsTo(Tsr::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Re-slice the parent's hours equally across its subtasks. Called by
     * WorkflowTask whenever the parent's expected_hours changes, and from
     * the create/delete hooks above.
     */
    public static function rebalanceFor(int $taskId): void
    {
        $parent = WorkflowTask::find($taskId);
        if (! $parent) return;

        // Only the ORIGINAL subtasks share the parent's K equally. Rework
        // subtasks (reworked_from_id set) are extra re-do work whose hours are
        // a case-scaled slice fixed at approval time — exclude them so they
        // neither dilute the split nor get their explicit hours overwritten.
        $subs = static::where('task_id', $taskId)
            ->whereNull('reworked_from_id')
            ->orderBy('order')->orderBy('id')->get();

        if ($subs->isEmpty()) return;

        $n = $subs->count();

        // Parent has no K → clear every slice.
        if ($parent->expected_hours === null) {
            foreach ($subs as $sub) {
                if ($sub->expected_hours !== null) {
                    $sub->expected_hours = null;
                    $sub->saveQuietly();
                }
            }
            return;
        }

        // Slice in whole cents with a largest-remainder carry so Σ(subs) ==
        // parent.expected_hours EXACTLY. round(K/n, 2) per slice would drift by
        // ±0.01–0.02h whenever K/n isn't representable at 2 dp. saveQuietly
        // bypasses the updating guard (which would otherwise revert the slice).
        $cents     = (int) round((float) $parent->expected_hours * 100);
        $baseCents = intdiv($cents, $n);
        $remainder = $cents - $baseCents * $n;   // first $remainder slices get +1 cent

        foreach ($subs->values() as $i => $sub) {
            $slice = ($baseCents + ($i < $remainder ? 1 : 0)) / 100;
            if ((float) $sub->expected_hours !== (float) $slice) {
                $sub->expected_hours = $slice;
                $sub->saveQuietly();
            }
        }
    }
}

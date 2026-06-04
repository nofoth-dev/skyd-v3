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
        'assigned_to',
        'name',
        'description',
        'order',
        'status',
        'status_before_hold',
        'employee_status',
        'assigned_date',
        'expected_hours',
        'opened_at',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'assigned_date'  => 'date',
        'expected_hours' => 'decimal:2',
        'opened_at'      => 'datetime',
        'started_at'     => 'datetime',
        'completed_at'   => 'datetime',
    ];

    protected static function booted(): void
    {
        // New subtask → defer slice computation to created() once siblings can
        // see the new row.
        static::creating(function (Subtask $sub) {
            $sub->expected_hours = null;
        });

        // Subtask hours are owned by the parent: ignore any incoming value and
        // re-derive from the current slice so Σ(subs) == parent.expected_hours
        // always holds.
        static::updating(function (Subtask $sub) {
            $parent = WorkflowTask::find($sub->task_id);
            if ($parent && $parent->expected_hours !== null) {
                $count = Subtask::where('task_id', $parent->id)->count();
                if ($count > 0) {
                    $sub->expected_hours = round((float) $parent->expected_hours / $count, 2);
                }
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

            $watched = ['assigned_to', 'assigned_date', 'expected_hours'];
            if (! array_intersect($watched, $changes)) {
                return;
            }
            // The scheduler runs on WorkflowTask records today; subtasks reuse
            // the same calendar/helper. Queue recompute by assignee.
            if ($sub->assigned_to) {
                TaskScheduler::fromConfig()->recomputeAssigneeQueue($sub->assigned_to);
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(WorkflowTask::class, 'task_id');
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

        $subs = static::where('task_id', $taskId)
            ->orderBy('order')->orderBy('id')->get();

        if ($subs->isEmpty()) return;

        $share = $parent->expected_hours === null
            ? null
            : round((float) $parent->expected_hours / $subs->count(), 2);

        foreach ($subs as $sub) {
            if ((float) $sub->expected_hours !== (float) $share) {
                $sub->expected_hours = $share;
                $sub->save();
            }
        }
    }
}

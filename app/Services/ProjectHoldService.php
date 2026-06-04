<?php

namespace App\Services;

use App\Models\Project;
use App\Models\Subtask;

/**
 * Puts a project's work on ice when it's moved to `hold`, and thaws it back
 * out when the project resumes.
 *
 * "Hold" means: the firm has paused this project (waiting on a payment, a
 * client decision, a permit — whatever the `hold_reason` records). Every task
 * the engineers could currently act on (status open / in_progress) is locked
 * so it drops out of their queues, and the status it held just before the
 * pause is stashed in `status_before_hold`. Resuming restores each row to
 * exactly that status — the workflow picks up where it left off.
 *
 * Only open / in_progress rows are touched: `locked` rows are already out of
 * play, and `done` / `skipped` rows are settled history we must not rewind.
 *
 * All writes go through saveQuietly() so the WorkflowTask / Subtask `saved`
 * hooks don't fire — locking a paused task must not re-notify the assignee,
 * re-run the scheduler, or cascade the DAG. Hold/resume is a pure status swap;
 * the underlying assignee / dates / hours never change, so P/Q/S stay valid.
 */
class ProjectHoldService
{
    /** Statuses that represent live, actionable work — the ones a hold freezes. */
    private const ACTIVE = ['open', 'in_progress'];

    /**
     * Freeze every active task + subtask under the project. Idempotent: a row
     * already locked (status_before_hold set) is left alone, so re-holding an
     * already-held project is a no-op on the task rows.
     */
    public function lockTasks(Project $project): void
    {
        $workflow = $project->workflow()->first();
        if (! $workflow) {
            return;
        }

        $taskIds = $workflow->tasks()->pluck('id');

        $workflow->tasks()
            ->whereIn('status', self::ACTIVE)
            ->whereNull('status_before_hold')
            ->get()
            ->each(function ($task) {
                $task->status_before_hold = $task->status;
                $task->status = 'locked';
                $task->saveQuietly();
            });

        Subtask::whereIn('task_id', $taskIds)
            ->whereIn('status', self::ACTIVE)
            ->whereNull('status_before_hold')
            ->get()
            ->each(function ($sub) {
                $sub->status_before_hold = $sub->status;
                $sub->status = 'locked';
                $sub->saveQuietly();
            });
    }

    /**
     * Thaw the project: restore every task + subtask that a prior hold locked
     * back to the status it held before the pause, and clear the snapshot.
     */
    public function restoreTasks(Project $project): void
    {
        $workflow = $project->workflow()->first();
        if (! $workflow) {
            return;
        }

        $taskIds = $workflow->tasks()->pluck('id');

        $workflow->tasks()
            ->whereNotNull('status_before_hold')
            ->get()
            ->each(fn ($task) => $this->restoreRow($task));

        Subtask::whereIn('task_id', $taskIds)
            ->whereNotNull('status_before_hold')
            ->get()
            ->each(fn ($sub) => $this->restoreRow($sub));
    }

    /**
     * Restore a single frozen row. We only re-apply the snapshot when the row
     * is still exactly where the hold left it (`locked`). If something moved
     * it to a settled state during the hold (e.g. an admin marked it done),
     * we must NOT rewind that — we just drop the now-stale snapshot. This
     * keeps the "never rewind settled work" guarantee even when a task is
     * mutated mid-hold.
     */
    private function restoreRow($row): void
    {
        if ($row->status === 'locked') {
            $row->status = $row->status_before_hold;
        }
        $row->status_before_hold = null;
        $row->saveQuietly();
    }
}

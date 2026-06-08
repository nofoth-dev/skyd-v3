<?php

use App\Models\User;
use App\Models\WorkflowTask;
use App\Services\TaskScheduler;
use Illuminate\Database\Migrations\Migration;

/**
 * Route EXISTING (not-yet-settled) accounting-method tasks — 2nd/3ird Payment,
 * just re-typed by the previous migration — onto the accountant, the same way
 * the WorkflowTask::created hook now does for new ones. Done/skipped tasks are
 * left as history. saves go through the model so the accountant is notified and
 * the queues (new + vacated) recompute. Data-preserving: only assignee/date move.
 */
return new class extends Migration
{
    public function up(): void
    {
        $acct = User::where('role', 'accountant')
            ->orWhereHas('secondaryRoles', fn ($q) => $q->where('role', 'accountant'))
            ->first();
        if (! $acct) {
            return; // no accountant yet — new tasks still auto-assign once one exists
        }

        $vacated = [];
        $tasks = WorkflowTask::whereHas('tsr', fn ($q) => $q->where('method', 'accounting'))
            ->whereDoesntHave('subtasks')
            ->whereNotIn('status', ['done', 'skipped'])
            ->get();

        foreach ($tasks as $task) {
            if ((int) $task->assigned_to === (int) $acct->id) {
                continue;
            }
            if ($task->assigned_to) {
                $vacated[(int) $task->assigned_to] = true;
            }
            $task->assigned_to   = $acct->id;
            $task->assigned_date = $task->assigned_date ?: now()->toDateString();
            $task->save();
        }

        $scheduler = TaskScheduler::fromConfig();
        foreach (array_keys($vacated) as $uid) {
            $scheduler->recomputeAssigneeQueue($uid);
        }
    }

    public function down(): void
    {
        // No-op: original per-task assignees aren't recoverable.
    }
};

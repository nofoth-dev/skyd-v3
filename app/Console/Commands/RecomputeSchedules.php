<?php

namespace App\Console\Commands;

use App\Models\Subtask;
use App\Models\WorkflowTask;
use App\Services\TaskScheduler;
use Illuminate\Console\Command;

/**
 * Non-destructive maintenance sweep: recompute the scheduling columns
 * (P · client_expected_finish, Q · actual_expected_finish, S · delay_working_days)
 * for every task from the current source data.
 *
 * This ONLY writes those three date columns via {@see TaskScheduler::recompute}
 * (which uses saveQuietly). It never touches the TSR catalog, workflow
 * templates, task assignments (`assigned_to` / `tsr_id`), case, or hours — so it
 * is safe to run on production at any time, and is idempotent.
 *
 * Use it to repair stale P/Q/S left by seeded data or a direct DB import,
 * WITHOUT re-running the (destructive) seeders. In normal app usage the
 * WorkflowTask `saved` hook keeps these fresh automatically, so you should
 * rarely need this — mainly once after a fresh seed / import.
 */
class RecomputeSchedules extends Command
{
    protected $signature = 'tasks:recompute-all';

    protected $description = 'Recompute P/Q/S scheduling columns for every task (non-destructive — never touches TSR, templates or assignments)';

    public function handle(): int
    {
        // fromConfig() gives the base calendar the firm holiday mask; the bare
        // container would auto-wire an empty-holiday calendar, ticking P through
        // Eid / National Day for the unassigned tasks in step 2.
        $scheduler = TaskScheduler::fromConfig();

        // 1) Assigned tasks — recompute each engineer's whole queue in chain
        //    order so the Q timeline links correctly. recomputeAssigneeQueue
        //    swaps in the per-engineer calendar (firm holidays + that user's
        //    leaves) for the duration of the pass. Container phases carry
        //    assigned_to=NULL — their subtasks hold the assignment, so union
        //    both tables to catch subtask-only engineers.
        $assigneeIds = WorkflowTask::query()
            ->whereNotNull('assigned_to')
            ->distinct()
            ->pluck('assigned_to')
            ->merge(
                Subtask::query()
                    ->whereNotNull('assigned_to')
                    ->distinct()
                    ->pluck('assigned_to')
            )
            ->unique()
            ->values();

        foreach ($assigneeIds as $userId) {
            $scheduler->recomputeAssigneeQueue((int) $userId);
        }

        // 2) Unassigned tasks have no Q chain, but P (client-promised finish)
        //    still derives from assigned_date + K — refresh those individually.
        $unassigned = WorkflowTask::query()
            ->whereNull('assigned_to')
            ->with(['tsr', 'workflow.project'])
            ->get();

        $unassigned->each(fn (WorkflowTask $t) => $scheduler->recompute($t));

        $this->info(sprintf(
            'Recomputed %d engineer queue(s) and %d unassigned task(s). No TSR / template / assignment data was touched.',
            $assigneeIds->count(),
            $unassigned->count(),
        ));

        return self::SUCCESS;
    }
}

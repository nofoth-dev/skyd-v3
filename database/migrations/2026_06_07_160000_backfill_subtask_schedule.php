<?php

use App\Models\Subtask;
use App\Models\WorkflowTask;
use App\Services\TaskScheduler;
use Illuminate\Database\Migrations\Migration;

/**
 * Backfill P/Q/S on existing subtasks (and re-chain leaf tasks alongside them)
 * now that subtasks are scheduled. Runs the merged queue recompute once for
 * every engineer who has any assigned task or subtask.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = collect()
            ->merge(WorkflowTask::query()->whereNotNull('assigned_to')->distinct()->pluck('assigned_to'))
            ->merge(Subtask::query()->whereNotNull('assigned_to')->distinct()->pluck('assigned_to'))
            ->unique()
            ->values();

        $scheduler = TaskScheduler::fromConfig();
        foreach ($ids as $uid) {
            $scheduler->recomputeAssigneeQueue((int) $uid);
        }
    }

    public function down(): void
    {
        // No-op: the recomputed schedule is derived, not original data.
    }
};

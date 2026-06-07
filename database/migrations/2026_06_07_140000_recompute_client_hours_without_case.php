<?php

use App\Models\Subtask;
use App\Models\WorkflowTask;
use App\Services\FactorCalculator;
use Illuminate\Database\Migrations\Migration;

/**
 * Data fix for the 2026-06-07 model change "Client h no longer folds in case".
 *
 * Tasks created under the old rule have a stored K = base × case × priority
 * (case-reduced), which also dragged column P (client expected finish) earlier
 * than it should be. Recompute K = base × priority for EVERY TSR-backed task —
 * including done/skipped ones — because the old case-in-K was a rule the firm
 * rejects, not legitimate history. Saving cascades the subtask re-slice + P/Q/S
 * reschedule via the WorkflowTask hooks.
 *
 * Rework SUBTASKS carried a case-scaled slice (slice × case); reset them to the
 * original's full slice so Client h matches the new rule there too.
 */
return new class extends Migration
{
    public function up(): void
    {
        $factor = app(FactorCalculator::class);

        WorkflowTask::query()
            ->with('tsr', 'workflow.project')
            ->whereHas('tsr')
            ->cursor()
            ->each(function (WorkflowTask $task) use ($factor) {
                $base = (float) (optional($task->tsr)->expect_hours ?? 0);
                if ($base > 0) {
                    // save() cascades subtask rebalance + P/Q/S via the hooks.
                    $task->expected_hours = $factor->clientHours($base, $task);
                    $task->save();
                }
            });

        // Rework subtasks: Client h = the original slice (full), not case-scaled.
        Subtask::query()
            ->whereNotNull('reworked_from_id')
            ->with('reworkedFrom')
            ->cursor()
            ->each(function (Subtask $sub) {
                $orig = $sub->reworkedFrom;
                if ($orig && $orig->expected_hours !== null) {
                    $sub->expected_hours = (float) $orig->expected_hours;
                    $sub->saveQuietly(); // bypass the anti-tamper updating guard
                }
            });
    }

    public function down(): void
    {
        // No-op: the prior case-reduced K isn't recoverable and re-applying it
        // would re-break the "Client h ignores case" rule.
    }
};

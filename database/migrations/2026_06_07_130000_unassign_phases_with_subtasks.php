<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Enforce the new invariant on existing data: a phase (workflow task) that owns
 * subtasks isn't assigned to one engineer — assignment lives on its subtasks.
 *
 * Clears assigned_to (and the now-meaningless Q / S it implied) on any
 * workflow_task that has at least one subtask. The assigned_date (J) is kept so
 * column P still computes. Idempotent; down() is a no-op (the old assignees
 * aren't recoverable and re-attaching them would re-break the invariant).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflow_tasks')
            ->whereIn('id', fn ($q) => $q->select('task_id')->distinct()->from('subtasks'))
            ->whereNotNull('assigned_to')
            ->update([
                'assigned_to'            => null,
                'actual_expected_finish' => null, // Q — needs an assignee
                'delay_working_days'     => null, // S — derived from Q
            ]);
    }

    public function down(): void
    {
        // No-op: prior assignees aren't recoverable, and restoring them would
        // re-violate the "phases with subtasks are unassigned" rule.
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Coordination, refinement (2026-06-11). The reminder cycle now counts from when
 * the ENGINEER marked the task done (employee_status='done'), not from when the
 * task opened — there's nothing to chase admin/PM about while the engineer is
 * still working. `employee_done_at` records that moment on both task tables;
 * the model stamps it whenever employee_status flips to 'done' (and clears it
 * when it flips back).
 *
 * Backfill: existing rows already at employee_status='done' get their
 * `updated_at` as a best-estimate anchor (the row's last change is, for a
 * ready-to-close task, when the engineer finished). Uses the query builder so
 * `updated_at` itself is NOT bumped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->timestamp('employee_done_at')->nullable()->after('coordination_notified_at');
        });
        Schema::table('subtasks', function (Blueprint $table) {
            $table->timestamp('employee_done_at')->nullable()->after('coordination_notified_at');
        });

        foreach (['workflow_tasks', 'subtasks'] as $tableName) {
            DB::table($tableName)
                ->where('employee_status', 'done')
                ->whereNull('employee_done_at')
                ->update(['employee_done_at' => DB::raw('`updated_at`')]);

            // Grace for rows the engineer already finished but that are still
            // awaiting sign-off: start the reminder clock at deploy time so the
            // FIRST nag waits a full cycle instead of firing on the deploy-morning
            // run (updated_at can be old, or bumped by quiet rebalances, so it's
            // not a reliable first anchor). Recurrence anchors on this thereafter.
            DB::table($tableName)
                ->where('employee_status', 'done')
                ->whereIn('status', ['open', 'in_progress'])
                ->whereNull('coordination_notified_at')
                ->update(['coordination_notified_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropColumn('employee_done_at');
        });
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn('employee_done_at');
        });
    }
};

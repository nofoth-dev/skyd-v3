<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subtasks become fully scheduled (2026-06-07): now that a phase with subtasks
 * is unassigned and its subtasks carry the real assignment, each subtask needs
 * its own P / Q / S / R — the parent no longer holds them.
 *
 *   client_expected_finish (P) · actual_expected_finish (Q) ·
 *   manual_override_finish (R) · delay_working_days (S)
 *
 * (T — delay-to-task — is derived live, never stored, same as WorkflowTask.)
 * TaskScheduler::recomputeAssigneeQueue now chains a subtask into its
 * assignee's queue alongside their leaf tasks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->timestamp('client_expected_finish')->nullable()->after('expected_hours');
            $table->timestamp('actual_expected_finish')->nullable()->after('client_expected_finish');
            $table->timestamp('manual_override_finish')->nullable()->after('actual_expected_finish');
            $table->integer('delay_working_days')->nullable()->after('manual_override_finish');
        });
    }

    public function down(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropColumn([
                'client_expected_finish',
                'actual_expected_finish',
                'manual_override_finish',
                'delay_working_days',
            ]);
        });
    }
};

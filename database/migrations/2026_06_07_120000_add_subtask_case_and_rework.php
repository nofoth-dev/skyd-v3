<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subtask-level edit/redesign requests.
 *
 * When a phase (main task) has subtasks, the engineer requests an edit /
 * redesign on a SINGLE subtask rather than the whole phase. Approving it
 * spawns a rework SUBTASK (mirrors the main-task rework), so:
 *
 *  - subtasks.case              → the subtask's own case (Normal default; a
 *                                  rework subtask carries edit/redesign)
 *  - subtasks.reworked_from_id  → the original subtask this is a rework of
 *  - task_case_requests.subtask_id        → the subtask the request targets
 *                                            (null = a main-task request)
 *  - task_case_requests.created_subtask_id → the rework subtask it spawned
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subtasks', function (Blueprint $table) {
            $table->enum('case', ['Normal', 'edit', 'redesign'])->default('Normal')->after('status');
            $table->foreignId('reworked_from_id')
                ->nullable()
                ->after('case')
                ->constrained('subtasks')
                ->nullOnDelete();
            $table->index('reworked_from_id');
        });

        Schema::table('task_case_requests', function (Blueprint $table) {
            $table->foreignId('subtask_id')
                ->nullable()
                ->after('task_id')
                ->constrained('subtasks')
                ->cascadeOnDelete();
            $table->foreignId('created_subtask_id')
                ->nullable()
                ->after('created_task_id')
                ->constrained('subtasks')
                ->nullOnDelete();
            $table->index(['subtask_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('task_case_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subtask_id');
            $table->dropConstrainedForeignId('created_subtask_id');
        });

        Schema::table('subtasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reworked_from_id');
            $table->dropColumn('case');
        });
    }
};

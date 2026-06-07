<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rework tracking for approved case-change requests.
 *
 * Approving an edit/redesign request no longer mutates the original task —
 * it spawns a NEW "rework" task so the engineer earns separate KPI for the
 * re-do (the scope change is often the client's, not theirs). Two nullable
 * links record the lineage:
 *
 *  - workflow_tasks.reworked_from_id    → the original task this is a rework of
 *  - task_case_requests.created_task_id → the rework task this request spawned
 *
 * Both nullOnDelete so pruning either side never breaks the other row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->foreignId('reworked_from_id')
                ->nullable()
                ->after('id')
                ->constrained('workflow_tasks')
                ->nullOnDelete();
        });

        Schema::table('task_case_requests', function (Blueprint $table) {
            $table->foreignId('created_task_id')
                ->nullable()
                ->after('task_id')
                ->constrained('workflow_tasks')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reworked_from_id');
        });

        Schema::table('task_case_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_task_id');
        });
    }
};

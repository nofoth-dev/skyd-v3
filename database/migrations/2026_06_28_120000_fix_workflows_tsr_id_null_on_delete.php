<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * workflows.tsr_id was the ONLY tsr_id FK declared cascadeOnDelete — every
 * other (workflow_tasks, subtasks, ad_hoc_tasks) uses nullOnDelete. With the
 * cascade in place, deleting a TSR silently wiped any standalone workflow
 * (tsr_id-set, project_id-null) together with its tasks/subtasks.
 *
 * Re-point the FK to nullOnDelete so deleting a TSR only nulls the link and
 * leaves the workflow intact, matching the rest of the schema. The column is
 * already nullable (see create_workflows_table); we re-assert it here so the
 * SET NULL action is always valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            // Drop the existing cascadeOnDelete FK (Laravel default name
            // workflows_tsr_id_foreign, resolved via the column array form).
            $table->dropForeign(['tsr_id']);
        });

        Schema::table('workflows', function (Blueprint $table) {
            $table->unsignedBigInteger('tsr_id')->nullable()->change();
            $table->foreign('tsr_id')
                ->references('id')->on('tsrs')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropForeign(['tsr_id']);
        });

        Schema::table('workflows', function (Blueprint $table) {
            $table->unsignedBigInteger('tsr_id')->nullable()->change();
            $table->foreign('tsr_id')
                ->references('id')->on('tsrs')
                ->cascadeOnDelete();
        });
    }
};

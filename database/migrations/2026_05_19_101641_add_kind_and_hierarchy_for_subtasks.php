<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // TSR kind: 'main' is a normal phase (has its own hours); 'subtask'
        // is a label-only TSR used under a main phase — hours are derived
        // from the parent slice and the catalog hour fields are ignored.
        Schema::table('tsrs', function (Blueprint $table) {
            $table->enum('kind', ['main', 'subtask'])->default('main')->after('method');
        });

        // Template-level hierarchy: a template task can now belong under
        // another template task, mirroring workflow_tasks.
        Schema::table('workflow_template_tasks', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('template_id')
                ->constrained('workflow_template_tasks')->cascadeOnDelete();
            $table->index(['template_id', 'parent_id', 'order']);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_template_tasks', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
            $table->dropIndex(['template_id', 'parent_id', 'order']);
            $table->dropColumn('parent_id');
        });

        Schema::table('tsrs', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
    }
};

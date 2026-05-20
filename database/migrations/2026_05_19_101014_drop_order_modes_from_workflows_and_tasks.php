<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gating is now a prerequisite DAG — the per-workflow and per-parent
        // "sequential/parallel" mode is dead weight. Drop it everywhere it
        // was stored.
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropColumn('top_level_mode');
        });

        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->dropColumn('children_mode');
        });

        Schema::table('workflow_template_tasks', function (Blueprint $table) {
            $table->dropColumn('children_mode');
        });

        Schema::table('workflow_templates', function (Blueprint $table) {
            $table->dropColumn('top_level_mode');
        });
    }

    public function down(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            $table->enum('top_level_mode', ['sequential', 'parallel'])->default('sequential');
        });

        Schema::table('workflow_tasks', function (Blueprint $table) {
            $table->enum('children_mode', ['sequential', 'parallel'])->default('parallel');
        });

        Schema::table('workflow_template_tasks', function (Blueprint $table) {
            $table->enum('children_mode', ['sequential', 'parallel'])->default('parallel');
        });

        Schema::table('workflow_templates', function (Blueprint $table) {
            $table->enum('top_level_mode', ['sequential', 'parallel'])->default('sequential');
        });
    }
};

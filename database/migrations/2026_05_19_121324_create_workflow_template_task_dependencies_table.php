<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Template-level DAG: a template task can declare prerequisites — other
     * template tasks that must be done before it opens. When the template is
     * applied to a project these edges are cloned into the runtime
     * workflow_task_dependencies table.
     */
    public function up(): void
    {
        Schema::create('workflow_template_task_dependencies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('workflow_template_tasks')->cascadeOnDelete();
            $table->foreignId('depends_on_task_id')->constrained('workflow_template_tasks')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['task_id', 'depends_on_task_id'], 'wttd_unique');
            $table->index('depends_on_task_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_template_task_dependencies');
    }
};

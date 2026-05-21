<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ad-hoc tasks: work the office does that doesn't fit the
 * project / workflow / TSR pipeline. Think one-off internal errands,
 * R&D spikes, paid leave that needs to be logged. They:
 *   - aren't linked to a project, workflow, or TSR
 *   - won't promote into the TSR catalog later
 *   - don't participate in the P/Q/S scheduler chain (no priority/area/LOD
 *     factors apply — hours and KPI are entered raw)
 *   - DO count toward the assignee's KPI total in the reports page
 *
 * Surfaces:
 *   /extras  — dedicated CRUD page (admin/pm create + assign, assignee
 *              updates employee_status)
 *   /sheet   — rows appear alongside main / subtask rows so the engineer's
 *              queue is the single place they look at "what am I doing"
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_hoc_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name');
            $table->text('description')->nullable();

            // Raw hours and KPI — no FactorCalculator math applies here.
            $table->decimal('hours', 8, 2)->default(0);
            $table->decimal('kpi_point', 8, 2)->nullable();

            $table->date('assigned_date')->nullable();

            $table->enum('status', ['open', 'in_progress', 'done', 'cancelled'])->default('open');
            $table->enum('employee_status', ['to_do', 'in_progress', 'done'])->default('to_do');

            $table->timestamp('opened_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['assigned_to', 'status']);
            $table->index('assigned_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_hoc_tasks');
    }
};
